<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use App\Support\PasswordAttemptLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Per-account password lockout. The route-level `throttle:5,1` on
 * /login is IP-keyed; this layer is email-keyed and catches the
 * credential-stuffing case (one account, many source IPs). Same
 * helper protects the current_password re-entry on /settings/account
 * so a stolen-session attacker can't grind from inside either.
 */
class PasswordLockoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // RateLimiter buckets live in the cache, which RefreshDatabase
        // doesn't touch. A test that locked an email out leaves that
        // bucket sitting; the next test (different DB rows but same
        // email!) sees stale failures. Wipe before each test.
        RateLimiter::clear(PasswordAttemptLimiter::key('login', 'principal@example.test'));
        RateLimiter::clear(PasswordAttemptLimiter::key('acct', 'principal@example.test'));
        RateLimiter::clear(PasswordAttemptLimiter::key('login', 'doesnt-exist@example.test'));
        // The /login route also wears the IP-keyed `throttle:5,1` —
        // exactly the same threshold. Disable it for these tests so we
        // can isolate the account-keyed layer; the route middleware has
        // its own coverage and isn't what we're testing here.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_login_locks_account_after_max_failed_attempts(): void
    {
        // Seed a real principal so MAX_ATTEMPTS-1 wrong passwords don't
        // also trip a "user not found" branch with different counters.
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test School',
            'phone' => '0911000111',
            'license_number' => 'L-1',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14),
        ]);
        User::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => 'Test',
            'email' => 'principal@example.test',
            'phone' => '0911000222',
            'password_hash' => Hash::make('correct-pass'),
            'role' => 'principal',
            'created_at' => now(),
        ]);

        // Burn through MAX_ATTEMPTS bad guesses. Each one returns the
        // generic "wrong email or password" — we don't reveal that the
        // account exists or that lockout is approaching.
        for ($i = 0; $i < PasswordAttemptLimiter::MAX_ATTEMPTS; $i++) {
            $this->post('/login', [
                'email' => 'principal@example.test',
                'password' => 'wrong-'.$i,
            ])->assertRedirect();
        }

        // The (MAX_ATTEMPTS + 1)-th attempt — even with the CORRECT
        // password — must be refused with the lockout message. This is
        // the whole point: once the bucket is full, no password gets in.
        // GuestUiLang middleware resets app locale per request, so the
        // localized lockout message comes back in whichever language
        // the cookie says — assert on a locale-stable token (the wait
        // window number) and the verifiable ground truth: the
        // PasswordAttemptLimiter reports the bucket as locked.
        $resp = $this->post('/login', [
            'email' => 'principal@example.test',
            'password' => 'correct-pass',
        ])->assertRedirect();
        $resp->assertSessionHas('error');
        $this->assertStringContainsString('15', (string) session('error'),
            'lockout message must surface the minutes-until-unlock');
        $this->assertNotNull(
            PasswordAttemptLimiter::lockoutSeconds('login', 'principal@example.test'),
            'the bucket must report locked after MAX_ATTEMPTS failures'
        );
    }

    public function test_successful_login_clears_failure_counter(): void
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Test School',
            'phone' => '0911000111',
            'license_number' => 'L-1',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14),
        ]);
        User::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => 'Test',
            'email' => 'principal@example.test',
            'phone' => '0911000222',
            'password_hash' => Hash::make('correct-pass'),
            'role' => 'principal',
            'phone_verified_at' => now(),
            'created_at' => now(),
        ]);

        // Two bad guesses, then the correct one — the bucket must be
        // wiped so a fat-fingered legit owner doesn't compound failures
        // across weeks of normal use.
        $this->post('/login', ['email' => 'principal@example.test', 'password' => 'wrong']);
        $this->post('/login', ['email' => 'principal@example.test', 'password' => 'wrong']);
        $this->post('/login', ['email' => 'principal@example.test', 'password' => 'correct-pass'])
            ->assertRedirect('/dashboard');

        $this->assertNull(
            PasswordAttemptLimiter::lockoutSeconds('login', 'principal@example.test'),
            'a successful login must clear the failure counter'
        );
    }

    public function test_unknown_email_still_increments_lockout_for_that_email(): void
    {
        // Wrong-email attempts shouldn't lock out the LEGITIMATE owner —
        // the bucket key is the typed email, so attempts against
        // non-existent accounts only fill that non-existent account's
        // bucket. Lookup-mismatch and password-mismatch share the same
        // generic error so an attacker can't enumerate users.
        for ($i = 0; $i < PasswordAttemptLimiter::MAX_ATTEMPTS; $i++) {
            $this->post('/login', [
                'email' => 'doesnt-exist@example.test',
                'password' => 'whatever-'.$i,
            ])->assertRedirect();
        }

        $this->assertNotNull(
            PasswordAttemptLimiter::lockoutSeconds('login', 'doesnt-exist@example.test')
        );
        $this->assertNull(
            PasswordAttemptLimiter::lockoutSeconds('login', 'principal@example.test'),
            'attempts against an unknown email must not bleed into a real account\'s bucket'
        );
    }

    public function test_settings_account_locks_after_max_wrong_current_password(): void
    {
        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];

        // Try to change phone with the wrong current_password
        // MAX_ATTEMPTS times; the form refuses each one and increments
        // the 'acct' bucket.
        for ($i = 0; $i < PasswordAttemptLimiter::MAX_ATTEMPTS; $i++) {
            $this->post('/settings/account', [
                'name' => $principal->name,
                'email' => $principal->email,
                'phone' => '0911555'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'current_password' => 'wrong-'.$i,
            ])->assertRedirect();
        }

        // The next attempt — even with the right password — gets the
        // lockout message, not the "wrong password" message. The submit
        // must be refused before any field is patched.
        $oldPhone = $principal->phone;
        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => '0911999000',
            'current_password' => 'hunter2hunter2',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame($oldPhone, User::find($principal->id)->phone,
            'a locked-out submit must not patch any field, even if the password is correct');
    }
}

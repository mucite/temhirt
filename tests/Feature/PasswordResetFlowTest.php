<?php

namespace Tests\Feature;

use App\Models\PasswordResetToken;
use App\Models\Session as SessionRow;
use App\Services\Sms\SmsGateway;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\CapturingSmsGateway;
use Tests\TestCase;

/**
 * Forgot password, end to end: ask by email, read the code from the SMS that was actually written,
 * set a new password with it, and sign in with that — and with nothing older.
 */
class PasswordResetFlowTest extends TestCase
{
    use RefreshDatabase;

    private CapturingSmsGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        // What the SMS actually said, as sent — the stored copy has the code masked.
        $this->gateway = new CapturingSmsGateway;
        $this->app->instance(SmsGateway::class, $this->gateway);
    }

    /** A principal with a known password, signed out. */
    private function principal(): array
    {
        $ctx = $this->actingAsPrincipal();
        $this->signOut();

        return $ctx;
    }

    /** Drop the session cookie the fixture attached, as a signed-out browser would have none. */
    private function signOut(): void
    {
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
        $this->flushSession();
    }

    /** The code from the newest reset SMS sent to this phone. */
    private function codeTextedTo(string $phone): ?string
    {
        $body = $this->gateway->lastBodyTo($phone);

        return $body && preg_match('/\b([2-9A-HJKMNP-Z]{8})\b/', $body, $m) ? $m[1] : null;
    }

    public function test_a_principal_resets_their_password_from_the_texted_code(): void
    {
        $ctx = $this->principal();
        $user = $ctx['user'];
        $otherDevice = TenantContext::runWithout(fn () => SessionRow::where('user_id', $user->id)->count());

        // 1. Ask, with the address typed in capitals — it is matched case-insensitively.
        $this->post('/forgot-password', ['email' => strtoupper($user->email)])
            ->assertRedirect(route('password.reset', ['email' => $user->email]))
            ->assertSessionHas('toast');

        // 2. The SMS went to the principal's own phone, carrying the code that was stored.
        $code = $this->codeTextedTo($user->phone);
        $this->assertNotNull($code, 'a reset SMS with a code was written');
        $this->assertTrue(PasswordResetToken::where('id', PasswordResetToken::codeHash($code))->where('user_id', $user->id)->exists());
        $this->assertFalse(PasswordResetToken::where('id', $code)->exists(), 'the code itself is not stored');

        // 3. The code page, then a new password with the code typed in lowercase.
        $this->get(route('password.reset', ['email' => $user->email]))->assertOk()->assertSee($user->email);
        $this->post('/reset-password', [
            'email' => $user->email,
            'code' => strtolower($code),
            'new_password' => 'a-new-password-2026',
            'new_password_confirmation' => 'a-new-password-2026',
        ])->assertRedirect('/dashboard');

        // 4. Every session that existed before is gone, and the code is spent.
        $this->assertGreaterThanOrEqual(1, $otherDevice);
        $this->assertSame(1, TenantContext::runWithout(fn () => SessionRow::where('user_id', $user->id)->count()),
            'only the session the reset itself opened remains');
        $this->assertNotNull(PasswordResetToken::find(PasswordResetToken::codeHash($code))->used_at);

        // 5. The new password signs in; the old one and the spent code do not.
        $this->signOut();
        $this->post('/login', ['email' => $user->email, 'password' => 'hunter2hunter2'])
            ->assertSessionHas('error');
        $this->post('/login', ['email' => $user->email, 'password' => 'a-new-password-2026'])
            ->assertRedirect();
        $this->post('/reset-password', [
            'email' => $user->email, 'code' => $code,
            'new_password' => 'another-one-2026', 'new_password_confirmation' => 'another-one-2026',
        ])->assertSessionHas('error', __('auth.reset.codeInvalid'));
    }

    public function test_a_new_code_cancels_the_one_before_it(): void
    {
        $ctx = $this->principal();
        $user = $ctx['user'];

        $this->post('/forgot-password', ['email' => $user->email]);
        $first = $this->codeTextedTo($user->phone);
        $this->post('/forgot-password', ['email' => $user->email]);
        $second = $this->codeTextedTo($user->phone);
        $this->assertNotSame($first, $second);

        $this->post('/reset-password', [
            'email' => $user->email, 'code' => $first,
            'new_password' => 'a-new-password-2026', 'new_password_confirmation' => 'a-new-password-2026',
        ])->assertSessionHas('error', __('auth.reset.codeInvalid'));

        $this->post('/reset-password', [
            'email' => $user->email, 'code' => $second,
            'new_password' => 'a-new-password-2026', 'new_password_confirmation' => 'a-new-password-2026',
        ])->assertRedirect('/dashboard');
    }

    public function test_an_unknown_address_looks_the_same_and_sends_nothing(): void
    {
        $this->principal();
        $before = TenantContext::runWithout(fn () => DB::table('sms_messages')->count());

        $this->post('/forgot-password', ['email' => 'nobody@example.test'])
            ->assertRedirect(route('password.reset', ['email' => 'nobody@example.test']))
            ->assertSessionHas('toast');

        $this->assertSame($before, TenantContext::runWithout(fn () => DB::table('sms_messages')->count()));
        $this->assertSame(0, PasswordResetToken::count());
    }

    public function test_an_expired_or_wrong_code_is_refused(): void
    {
        $ctx = $this->principal();
        $user = $ctx['user'];
        PasswordResetToken::create(['id' => PasswordResetToken::codeHash('EXPRD234'), 'user_id' => $user->id, 'expires_at' => now()->subMinute()]);

        foreach (['EXPRD234', 'WRNGC0DE'] as $code) {
            $this->post('/reset-password', [
                'email' => $user->email, 'code' => $code,
                'new_password' => 'a-new-password-2026', 'new_password_confirmation' => 'a-new-password-2026',
            ])->assertSessionHas('error', __('auth.reset.codeInvalid'));
        }
        $this->post('/login', ['email' => $user->email, 'password' => 'hunter2hunter2'])->assertRedirect();
    }
}

<?php

namespace Tests\Feature;

use App\Models\Invite;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The join link is a bearer credential: whoever opens it becomes a member
 * of that school. These tests pin the properties that stop one being taken
 * over.
 *
 *   - the token is never stored, only its hash, so a leaked invites table
 *     (backup, replica, support query) yields nothing usable
 *   - acceptance is exactly-once even under concurrent requests
 *   - identity comes from the invite row, never from the form, so the
 *     person accepting cannot choose their own email, role or school
 */
class InviteTokenSecurityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Seed an invite directly.
     *
     * The join routes sit behind `guest`, and actingAsPrincipal() leaves a
     * session cookie that survives into later requests in the same test —
     * which would redirect every /join call to the dashboard and quietly
     * void the assertions. Building the row here keeps these tests where
     * the threat actually is: an anonymous holder of a link.
     *
     * @return array{token:string, invite:Invite, schoolId:string}
     */
    private function seedInvite(array $overrides = []): array
    {
        $school = School::create([
            'id' => (string) Str::uuid(), 'name' => 'Bole Primary',
            'phone' => '0911000111', 'license_number' => 'L-1',
            'region' => 'Addis Ababa', 'city' => 'Addis',
            'kyc_status' => 'verified', 'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14), 'sms_sender' => 'TEMHIRT',
        ]);
        $class = SchoolClass::create([
            'id' => (string) Str::uuid(), 'school_id' => $school->id,
            'name' => '4A', 'grade_level' => '4', 'section' => 'A', 'created_at' => now(),
        ]);

        $token = Str::random(48);
        $invite = Invite::create(array_merge([
            'id' => Invite::tokenHash($token),
            'school_id' => $school->id,
            'email' => 'hiwot@example.test',
            'name' => 'Hiwot Assefa',
            'role' => 'teacher',
            'expires_at' => now()->addHours((int) config('auth.invite_expiry_hours')),
            'assigned_classes' => json_encode([
                ['class_id' => $class->id, 'subjects' => ['Mathematics'], 'is_primary' => true],
            ]),
            'created_at' => now(),
        ], $overrides));

        return ['token' => $token, 'invite' => $invite, 'schoolId' => $school->id];
    }

    /** The principal-facing path, to prove the controller hashes too. */
    public function test_the_invite_controller_stores_only_the_hash(): void
    {
        $ctx = $this->actingAsPrincipal();

        $this->post('/settings/teachers/invite', [
            'name' => 'Hiwot Assefa',
            'email' => 'hiwot@example.test',
            'role' => 'teacher',
            'assignments' => [$ctx['class']->id => ['is_primary' => '1', 'subjects' => ['Mathematics']]],
        ])->assertRedirect();

        $url = session('inviteUrl');
        $this->assertNotNull($url, 'the principal is shown the link');
        $token = basename((string) parse_url($url, PHP_URL_PATH));

        $invite = Invite::firstOrFail();
        $this->assertSame(Invite::tokenHash($token), $invite->id);
        $this->assertNotSame($token, $invite->id);
    }

    public function test_only_the_hash_is_persisted(): void
    {
        ['token' => $token, 'invite' => $invite] = $this->seedInvite();

        $this->assertSame(64, strlen($invite->id), 'sha256 hex');

        // Nothing anywhere in the row carries the raw token.
        $row = (array) DB::table('invites')->where('id', $invite->id)->first();
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString(
                $token,
                (string) $value,
                "raw token leaked into invites.{$column}",
            );
        }
    }

    /** The plaintext link still works — hashing is transparent to the user. */
    public function test_the_shared_link_opens_and_accepts(): void
    {
        ['token' => $token] = $this->seedInvite();

        $this->get('/join/'.$token)->assertOk()->assertSee('Hiwot Assefa');
        $this->post('/join/'.$token, ['phone' => '0911000777', 'password' => 'hunter2hunter2'])->assertRedirect('/dashboard');

        $user = User::where('email', 'hiwot@example.test')->firstOrFail();
        $this->assertSame('teacher', $user->role);
    }

    /** Guessing the stored value is not a way in. */
    public function test_the_stored_hash_is_not_itself_a_usable_token(): void
    {
        ['invite' => $invite] = $this->seedInvite();

        // Someone who reads the database and tries the column value.
        $this->get('/join/'.$invite->id)->assertOk()->assertSee(__('auth.join.invalid.title'));
        $this->post('/join/'.$invite->id, ['phone' => '0911000777', 'password' => 'hunter2hunter2'])
            ->assertSessionHas('error');

        $this->assertSame(0, User::where('email', 'hiwot@example.test')->count());
    }

    /** One link, one account — even if it is submitted twice. */
    public function test_a_spent_link_cannot_be_replayed(): void
    {
        ['token' => $token] = $this->seedInvite();

        $this->post('/join/'.$token, ['phone' => '0911000777', 'password' => 'hunter2hunter2'])->assertRedirect('/dashboard');

        // Second submission of the same link: refused, and no second user.
        $this->post('/join/'.$token, ['phone' => '0911000777', 'password' => 'different-pass-99'])
            ->assertSessionHas('error');

        $this->assertSame(1, User::where('email', 'hiwot@example.test')->count());
    }

    /**
     * The atomic claim is what makes replay safe under concurrency: the
     * conditional UPDATE only flips a still-pending row, so a second
     * request that read the invite before the first finished still loses.
     */
    public function test_the_claim_is_conditional_not_a_blind_stamp(): void
    {
        ['token' => $token, 'invite' => $invite] = $this->seedInvite();

        $first = Invite::where('id', Invite::tokenHash($token))
            ->whereNull('accepted_at')->whereNull('cancelled_at')
            ->where('expires_at', '>', now())
            ->update(['accepted_at' => now()]);

        $second = Invite::where('id', Invite::tokenHash($token))
            ->whereNull('accepted_at')->whereNull('cancelled_at')
            ->where('expires_at', '>', now())
            ->update(['accepted_at' => now()]);

        $this->assertSame(1, $first, 'first claim wins');
        $this->assertSame(0, $second, 'second claim must find nothing to flip');
        $this->assertNotNull($invite->fresh()->accepted_at);
    }

    /** A cancelled invite is dead even though the link still exists. */
    public function test_cancelled_and_expired_links_are_refused(): void
    {
        ['token' => $token, 'invite' => $invite] = $this->seedInvite();

        $invite->update(['cancelled_at' => now()]);
        $this->get('/join/'.$token)->assertOk()->assertSee(__('auth.join.invalid.title'));
        $this->post('/join/'.$token, ['phone' => '0911000777', 'password' => 'hunter2hunter2'])->assertSessionHas('error');

        $invite->update(['cancelled_at' => null, 'expires_at' => now()->subDay()]);
        $this->post('/join/'.$token, ['phone' => '0911000777', 'password' => 'hunter2hunter2'])->assertSessionHas('error');

        $this->assertSame(0, User::where('email', 'hiwot@example.test')->count());
    }

    /**
     * The account is built from the invite row, so posting a different
     * email, role or school alongside the password changes nothing. This
     * is what stops a teacher link being escalated into a principal one.
     */
    public function test_the_form_cannot_choose_its_own_identity(): void
    {
        ['token' => $token, 'schoolId' => $schoolId] = $this->seedInvite();

        $this->post('/join/'.$token, [
            'phone' => '0911000777',
            'password' => 'hunter2hunter2',
            'email' => 'attacker@evil.test',
            'role' => 'principal',
            'school_id' => (string) Str::uuid(),
            'name' => 'Someone Else',
        ])->assertRedirect('/dashboard');

        $this->assertSame(0, User::where('email', 'attacker@evil.test')->count());

        $user = User::where('email', 'hiwot@example.test')->firstOrFail();
        $this->assertSame('teacher', $user->role, 'role comes from the invite, not the form');
        $this->assertSame($schoolId, $user->school_id, 'school comes from the invite');
        $this->assertSame('Hiwot Assefa', $user->name);
    }

    /**
     * The window is the exposure: nothing ties acceptance to the invited
     * person, so a link that outlives its usefulness is standing access
     * for whoever comes across it.
     */
    public function test_the_link_expires_in_the_configured_window(): void
    {
        $hours = (int) config('auth.invite_expiry_hours');
        $this->assertSame(48, $hours, 'default window is 48 hours');

        $ctx = $this->actingAsPrincipal();
        $this->post('/settings/teachers/invite', [
            'name' => 'Hiwot Assefa',
            'email' => 'hiwot@example.test',
            'role' => 'teacher',
            'assignments' => [$ctx['class']->id => ['is_primary' => '1', 'subjects' => ['Mathematics']]],
        ])->assertRedirect();

        $invite = Invite::firstOrFail();
        $this->assertEqualsWithDelta(
            $hours,
            now()->diffInHours($invite->expires_at, false),
            1,
            'issued invite should expire in the configured window',
        );
    }

    /** An hour past the window, the link is dead. */
    public function test_a_link_just_past_the_window_is_refused(): void
    {
        $hours = (int) config('auth.invite_expiry_hours');
        ['token' => $token] = $this->seedInvite([
            'expires_at' => now()->subHours(1),
        ]);

        $this->get('/join/'.$token)->assertOk()->assertSee(__('auth.join.expiredTitle'));
        $this->post('/join/'.$token, ['phone' => '0911000777', 'password' => 'hunter2hunter2'])->assertSessionHas('error');
        $this->assertSame(0, User::where('email', 'hiwot@example.test')->count());

        // ...and comfortably inside it, still alive.
        ['token' => $live] = $this->seedInvite([
            'email' => 'second@example.test',
            'expires_at' => now()->addHours($hours - 1),
        ]);
        $this->get('/join/'.$live)->assertOk()->assertSee('Hiwot Assefa');
    }

    /**
     * Shortening the window only helps if the links already in circulation
     * come down too — those are the ones that have had time to be
     * forwarded. The migration caps them; it must never lengthen one.
     */
    public function test_the_migration_caps_invites_issued_under_the_old_window(): void
    {
        $hours = (int) config('auth.invite_expiry_hours');

        // Issued under the old 14-day window.
        ['invite' => $stale] = $this->seedInvite(['expires_at' => now()->addDays(14)]);

        // Already shorter than the window — must keep its own date.
        ['invite' => $soon] = $this->seedInvite([
            'email' => 'soon@example.test',
            'expires_at' => now()->addHours(2),
        ]);
        $soonExpiry = $soon->expires_at;

        // Dead rows are left alone whatever the column says.
        ['invite' => $accepted] = $this->seedInvite([
            'email' => 'accepted@example.test',
            'expires_at' => now()->addDays(14),
            'accepted_at' => now(),
        ]);
        $acceptedExpiry = $accepted->expires_at;

        (require database_path('migrations/2026_08_27_000200_cap_pending_invite_expiry.php'))->up();

        $this->assertEqualsWithDelta(
            $hours,
            now()->diffInHours($stale->fresh()->expires_at, false),
            1,
            'a 14-day invite should be capped to the current window',
        );
        $this->assertEquals(
            $soonExpiry->timestamp,
            $soon->fresh()->expires_at->timestamp,
            'an invite expiring sooner must not be extended',
        );
        $this->assertEquals(
            $acceptedExpiry->timestamp,
            $accepted->fresh()->expires_at->timestamp,
            'accepted invites are untouched',
        );
    }

    /** A taken address gets a message, not a duplicate-key 500. */
    public function test_duplicate_email_is_handled_gracefully(): void
    {
        ['token' => $token] = $this->seedInvite();

        // Same address, different school — users.email is globally unique.
        $other = School::create([
            'id' => (string) Str::uuid(), 'name' => 'Other School',
            'phone' => '0911000222', 'license_number' => 'L-2',
            'region' => 'Addis Ababa', 'city' => 'Addis',
            'kyc_status' => 'verified', 'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14),
        ]);
        User::create([
            'id' => (string) Str::uuid(), 'school_id' => $other->id,
            'name' => 'Squatter', 'email' => 'hiwot@example.test',
            'password_hash' => 'x', 'role' => 'teacher', 'created_at' => now(),
        ]);

        $this->post('/join/'.$token, ['phone' => '0911000777', 'password' => 'hunter2hunter2'])
            ->assertSessionHas('error');
    }

    public function test_joining_requires_the_invitees_own_phone_and_stores_it(): void
    {
        ['token' => $token] = $this->seedInvite();

        $this->post('/join/'.$token, ['password' => 'hunter2hunter2'])
            ->assertSessionHasErrors('phone');

        // Excel-style / international input is normalised like signup.
        $this->post('/join/'.$token, ['phone' => '+251 933 169 421', 'password' => 'hunter2hunter2'])
            ->assertRedirect('/dashboard');
        $this->assertSame('0933169421', \App\Models\User::where('email', 'hiwot@example.test')->value('phone'));
    }
}

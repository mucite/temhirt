<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\AdminAction;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the platform-admin sender-ID controls. Two paths:
 * per-school (POST /admin/schools/{id}/sender) and bulk
 * (POST /admin/schools/sender/bulk). Both write audit rows, both
 * reset to platform default on empty submission, and both are gated
 * behind super-admin role.
 */
class AdminSetSenderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Spin up a super-admin user + session cookie. Mirrors
     * actingAsPrincipal()'s shape, but the role is `super_admin` and
     * the school_id is the internal `platform-admin` row that
     * AuthSchool special-cases (no tenant scoping for these users).
     *
     * @return array{user:User}
     */
    private function actingAsSuperAdmin(): array
    {
        // The "platform-admin" School row exists in real deploys via
        // PlatformAdminSeeder; in-memory tests have to insert it.
        School::firstOrCreate(['id' => 'platform-admin'], [
            'name' => 'Temhirt Platform',
            'phone' => '0911000000',
            'license_number' => 'PLATFORM',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'school',
        ]);

        $admin = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => 'platform-admin',
            'name' => 'Platform Admin',
            'email' => 'admin@example.test',
            'phone' => '0911000999',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'super_admin',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
            // TOTP must be enabled for super-admin requests to leave
            // the /admin/security enrollment page — otherwise every
            // POST redirects to setup and the controllers never run.
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_enabled_at' => now(),
            'created_at' => now(),
        ]);

        $sessionId = Str::random(64);
        SessionRow::create([
            'id' => $sessionId,
            'user_id' => $admin->id,
            'expires_at' => now()->addDays(30),
            'last_activity_at' => now(),
        ]);
        $this->withUnencryptedCookie(AuthSchool::SESSION_COOKIE, $sessionId);

        return ['user' => $admin];
    }

    private function makeSchool(string $name, ?string $sender = null): School
    {
        return School::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'phone' => '0911000111',
            'license_number' => 'L-'.Str::random(4),
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14),
            'sms_sender' => $sender,
        ]);
    }

    public function test_super_admin_can_set_sender_for_one_school(): void
    {
        $this->actingAsSuperAdmin();
        $s = $this->makeSchool('A School');

        $this->post('/admin/schools/'.$s->id.'/sender', [
            'sender' => 'BOLE01',
            'reason' => 'Bole Primary registered the BOLE01 sender with AfroMessage on 2026-04-29.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('BOLE01', School::find($s->id)->sms_sender);

        $audit = AdminAction::where('school_id', $s->id)->where('action', 'set_sender')->first();
        $this->assertNotNull($audit, 'an admin_action row must record the change');
        $this->assertArrayHasKey('previous', $audit->payload);
        $this->assertNull($audit->payload['previous']);
        $this->assertSame('BOLE01', $audit->payload['new'] ?? null);
    }

    public function test_empty_sender_resets_to_platform_default_marker(): void
    {
        $this->actingAsSuperAdmin();
        $s = $this->makeSchool('A School', 'OLDSND');

        $this->post('/admin/schools/'.$s->id.'/sender', [
            'sender' => '',
            'reason' => 'Roll back to platform default — provider deactivated the custom sender.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Reset writes NULL so effectiveSmsSender() returns null and the
        // school falls back to the platform default.
        $fresh = School::find($s->id);
        $this->assertNull($fresh->sms_sender);
        $this->assertNull($fresh->effectiveSmsSender());
    }

    public function test_invalid_sender_id_is_rejected(): void
    {
        $this->actingAsSuperAdmin();
        $s = $this->makeSchool('A School', 'OK01');

        // Too short, special chars, too long — all must be refused without
        // touching the column. AfroMessage rejects these on its end too,
        // so blocking at the form prevents wasted gateway round-trips.
        foreach (['XY', 'ab cdef', 'TOOLONGSENDERID', '!!!'] as $bad) {
            $this->post('/admin/schools/'.$s->id.'/sender', [
                'sender' => $bad,
                'reason' => 'Trying invalid value '.$bad,
            ])->assertRedirect()->assertSessionHasErrors('sender');
        }

        $this->assertSame('OK01', School::find($s->id)->sms_sender,
            'no rejected attempt may persist to the column');
    }

    public function test_reason_is_required(): void
    {
        $this->actingAsSuperAdmin();
        $s = $this->makeSchool('A School', 'OK01');

        $this->post('/admin/schools/'.$s->id.'/sender', [
            'sender' => 'NEW01',
            // reason intentionally omitted
        ])->assertRedirect()->assertSessionHasErrors('reason');

        $this->assertSame('OK01', School::find($s->id)->sms_sender);
        $this->assertSame(0, AdminAction::where('school_id', $s->id)->count(),
            'no audit row may be written for a refused submission');
    }

    public function test_bulk_sets_sender_for_many_schools_with_per_school_audit(): void
    {
        $this->actingAsSuperAdmin();
        $s1 = $this->makeSchool('A');
        $s2 = $this->makeSchool('B');
        $s3 = $this->makeSchool('C');

        $this->post('/admin/schools/sender/bulk', [
            'sender' => 'ADDIS',
            'school_ids' => [$s1->id, $s2->id, $s3->id],
            'reason' => 'Pilot region rollout — Addis sender approved by AfroMessage.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('ADDIS', School::find($s1->id)->sms_sender);
        $this->assertSame('ADDIS', School::find($s2->id)->sms_sender);
        $this->assertSame('ADDIS', School::find($s3->id)->sms_sender);

        // Three schools → three audit rows. Bulk is a convenience over the
        // single path, NOT a different operation — the trail stays
        // per-school so a compliance review reads cleanly.
        $this->assertSame(3, AdminAction::where('action', 'set_sender_bulk')->count());
    }

    public function test_bulk_skips_platform_admin_row_silently(): void
    {
        $this->actingAsSuperAdmin();
        $s1 = $this->makeSchool('Real School');

        // Caller throws in the internal 'platform-admin' row — the
        // controller filters it out, we only update the real school.
        $this->post('/admin/schools/sender/bulk', [
            'sender' => 'TEST',
            'school_ids' => [$s1->id, 'platform-admin'],
            'reason' => 'Verifying platform-admin is excluded from bulk operations.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('TEST', School::find($s1->id)->sms_sender);
        // Internal platform row must not be touched.
        $this->assertNotSame('TEST', School::find('platform-admin')->sms_sender);
        // Audit row for the real school only.
        $this->assertSame(1, AdminAction::where('action', 'set_sender_bulk')->count());
    }

    public function test_non_super_admin_is_blocked_at_route_level(): void
    {
        // Principals (non-super-admin) hitting /admin/* must 403 — the
        // SuperAdmin middleware is the gate that protects this surface.
        $ctx = $this->actingAsPrincipal();
        $s = $this->makeSchool('Their School');

        $this->post('/admin/schools/'.$s->id.'/sender', [
            'sender' => 'STEAL',
            'reason' => 'Trying to escalate via crafted POST.',
        ])->assertForbidden();

        $this->assertNull(School::find($s->id)->sms_sender,
            'a non-super-admin POST must not mutate the column');
    }

    public function test_super_admin_can_set_platform_default_sender(): void
    {
        $this->actingAsSuperAdmin();

        // Sanity: before the admin writes anything, platformDefaultSender()
        // returns the env-driven fallback — proves we're testing the
        // resolver flip, not just persistence.
        config(['services.sms.sender' => 'TMHIRT']);
        $this->assertSame('TMHIRT', School::platformDefaultSender());

        $this->post('/admin/schools/sender/platform-default', [
            'sender' => 'PLATFORM',
            'reason' => 'AfroMessage approved PLATFORM as our default sender on 2026-04-30 — switching every default-using school across.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Persisted on the platform-admin row's sms_sender column…
        $this->assertSame('PLATFORM', School::find('platform-admin')->sms_sender);
        // …and the resolver now returns it ahead of the env config.
        $this->assertSame('PLATFORM', School::platformDefaultSender());

        $audit = AdminAction::where('action', 'set_platform_sender')->first();
        $this->assertNotNull($audit, 'platform-default change must be audited');
        $this->assertSame('platform-admin', $audit->school_id,
            'audit row scopes to the platform-admin school for clean compliance pulls');
        $this->assertArrayHasKey('previous', $audit->payload);
        $this->assertNull($audit->payload['previous']);
        $this->assertSame('PLATFORM', $audit->payload['new'] ?? null);
    }

    public function test_empty_platform_default_falls_back_to_env_config(): void
    {
        $this->actingAsSuperAdmin();

        // Seed a real platform-default first so the empty submission has
        // something to roll back from.
        School::find('platform-admin')->update(['sms_sender' => 'OLDFLT']);
        config(['services.sms.sender' => 'TMHIRT']);

        $this->post('/admin/schools/sender/platform-default', [
            'sender' => '',
            'reason' => 'Rolling back to env-driven default while AfroMessage re-approves the sender.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Empty input writes NULL so effectiveSmsSender() returns null
        // and the resolver falls through to services.sms.sender.
        $this->assertNull(School::find('platform-admin')->sms_sender);
        $this->assertSame('TMHIRT', School::platformDefaultSender());
    }

    public function test_platform_default_validation_refuses_bad_sender_and_missing_reason(): void
    {
        $this->actingAsSuperAdmin();
        School::find('platform-admin')->update(['sms_sender' => 'KEEP01']);

        // Bad sender format — reused regex from setSender; same constraint
        // applies because AfroMessage's accepted-IDs format doesn't change
        // just because the sender is platform-wide.
        $this->post('/admin/schools/sender/platform-default', [
            'sender' => 'has space',
            'reason' => 'Invalid attempt — must be rejected.',
        ])->assertRedirect()->assertSessionHasErrors('sender');

        // Missing reason — required for the audit trail.
        $this->post('/admin/schools/sender/platform-default', [
            'sender' => 'NEWFLT',
            // reason omitted
        ])->assertRedirect()->assertSessionHasErrors('reason');

        $this->assertSame('KEEP01', School::find('platform-admin')->sms_sender,
            'no rejected attempt may persist to the platform-admin row');
        $this->assertSame(0, AdminAction::where('action', 'set_platform_sender')->count(),
            'no audit row may be written for refused submissions');
    }

    public function test_non_super_admin_is_blocked_from_setting_platform_default(): void
    {
        $this->actingAsPrincipal();
        // Test setup didn't seed the platform-admin row; create it so the
        // assertion below proves it didn't change rather than just NotFound.
        School::firstOrCreate(['id' => 'platform-admin'], [
            'name' => 'Temhirt Platform',
            'phone' => '0911000000',
            'license_number' => 'PLATFORM',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'school',
            'sms_sender' => 'BEFORE',
        ]);

        $this->post('/admin/schools/sender/platform-default', [
            'sender' => 'HIJACK',
            'reason' => 'Should never land — principal has no super-admin role.',
        ])->assertForbidden();

        $this->assertSame('BEFORE', School::find('platform-admin')->sms_sender,
            'a non-super-admin POST must not mutate the platform-default sender');
    }
}

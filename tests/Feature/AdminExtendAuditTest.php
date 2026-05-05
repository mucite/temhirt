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
 * Pin the invariant that extendTrial / extendPeriod write the actual
 * BEFORE-state into the audit row's `previous` field, not the just-
 * written value.
 *
 * Regression context: the original implementation called $row->getOriginal()
 * AFTER $row->update(), but Eloquent syncs originals to current values on
 * save — so the audit row's previous and new were identical. The fix
 * captures the before-state into a local variable up front and a
 * transaction wraps both writes so a partial failure can't leave the
 * audit row out of sync with the schools row.
 */
class AdminExtendAuditTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsSuperAdmin(): User
    {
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
            'name' => 'Super Admin',
            'email' => 'admin-extend@example.test',
            'phone' => '0911000999',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'super_admin',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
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

        return $admin;
    }

    public function test_extend_trial_audit_records_real_previous_date(): void
    {
        $this->actingAsSuperAdmin();

        $priorTrialEnd = now()->addDays(5)->startOfMinute();
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Bole Primary',
            'phone' => '0911000111',
            'license_number' => 'L-EXT-'.Str::random(4),
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => $priorTrialEnd,
        ]);

        $this->post('/admin/schools/'.$school->id.'/extend-trial', [
            'days' => 7,
            'reason' => 'Verified principal asked for an extra week to onboard staff.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $audit = AdminAction::where('school_id', $school->id)
            ->where('action', 'extend_trial')->first();

        $this->assertNotNull($audit, 'extend_trial must write an audit row');
        $this->assertNotSame($audit->payload['previous'], $audit->payload['new'],
            'audit previous must be the BEFORE date, not equal to new');
        $this->assertSame(
            $priorTrialEnd->toIso8601String(),
            $audit->payload['previous'],
            'audit previous must match the school\'s pre-update trial_ends_at'
        );
    }

    public function test_extend_period_audit_records_real_previous_state(): void
    {
        $this->actingAsSuperAdmin();

        $priorEnd = now()->addDays(10)->startOfMinute();
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Bole Primary',
            'phone' => '0911000112',
            'license_number' => 'L-EXT2-'.Str::random(4),
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial', // priorPlan must be captured as 'trial'
            'current_period_end' => $priorEnd,
        ]);

        $this->post('/admin/schools/'.$school->id.'/extend-period', [
            'days' => 30,
            'reason' => 'Cash-paid offline; granting 30 days while we onboard them onto Chapa.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $audit = AdminAction::where('school_id', $school->id)
            ->where('action', 'extend_period')->first();

        $this->assertNotNull($audit);
        $this->assertSame(
            $priorEnd->toIso8601String(),
            $audit->payload['previous'],
            'audit previous must match the school\'s pre-update current_period_end'
        );
        $this->assertSame('trial', $audit->payload['priorPlan'],
            'priorPlan must be the pre-update plan, not the new "school" plan');
        $this->assertNotSame($audit->payload['previous'], $audit->payload['new']);

        // School itself was correctly mutated.
        $this->assertSame('school', $school->fresh()->plan);
    }
}

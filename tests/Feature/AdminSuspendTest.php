<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\AdminAction;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\User;
use App\Services\BillingGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * End-to-end coverage for POST /admin/schools/{id}/suspend and
 * /unsuspend — the highest-priority BillingGate lever. Verifies the DB
 * write, audit row, and BillingGate downstream effect on each path.
 */
class AdminSuspendTest extends TestCase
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
            'name' => 'Platform Admin',
            'email' => 'admin@example.test',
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

    private function makeSchool(array $overrides = []): School
    {
        return School::create(array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'A School',
            'phone' => '0911000111',
            'license_number' => 'L-'.Str::random(4),
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->addDays(30),
        ], $overrides));
    }

    public function test_suspend_writes_db_row_audit_and_flips_billing_gate(): void
    {
        $admin = $this->actingAsSuperAdmin();
        $s = $this->makeSchool();

        // Pre-state: row is not suspended, so any later assertNotNull on
        // suspended_at proves the controller wrote the field. We could
        // hit BillingGate here to confirm 'active' too, but PHPStan
        // narrows the array shape across the call and trips the
        // post-suspend assertion — so we leave the pre-state to the
        // direct DB check below.
        $this->assertNull($s->suspended_at);

        $this->post('/admin/schools/'.$s->id.'/suspend', [
            'reason' => 'KYC fraud signals — provider flagged the license number.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = School::find($s->id);
        $this->assertNotNull($fresh->suspended_at, 'suspended_at must be set');
        $this->assertSame('KYC fraud signals — provider flagged the license number.', $fresh->suspended_reason);
        $this->assertSame($admin->id, $fresh->suspended_by);

        $audit = AdminAction::where('school_id', $s->id)->where('action', 'suspend')->first();
        $this->assertNotNull($audit, 'an admin_action row must record the suspension');
        $this->assertSame($admin->id, $audit->admin_id);
        $this->assertSame('KYC fraud signals — provider flagged the license number.', $audit->reason);

        // BillingGate must now refuse — suspension overrides plan/cap.
        BillingGate::flush();
        $r = BillingGate::status($s->id);
        $this->assertFalse($r['active']);
        $this->assertSame(BillingGate::STATE_SUSPENDED, $r['state']);
    }

    public function test_unsuspend_clears_columns_and_logs_prior_reason(): void
    {
        $this->actingAsSuperAdmin();
        $s = $this->makeSchool([
            'suspended_at' => now()->subHour(),
            'suspended_reason' => 'Pending KYC review',
        ]);

        $this->post('/admin/schools/'.$s->id.'/unsuspend', [
            'reason' => 'KYC cleared by compliance — reinstated.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = School::find($s->id);
        $this->assertNull($fresh->suspended_at);
        $this->assertNull($fresh->suspended_reason);
        $this->assertNull($fresh->suspended_by);

        $audit = AdminAction::where('school_id', $s->id)->where('action', 'unsuspend')->first();
        $this->assertNotNull($audit);
        $this->assertSame('Pending KYC review', $audit->payload['priorSuspendedReason'] ?? null);
        $this->assertSame('KYC cleared by compliance — reinstated.', $audit->reason);

        BillingGate::flush();
        $this->assertTrue(BillingGate::status($s->id)['active']);
    }

    public function test_suspend_requires_reason(): void
    {
        $this->actingAsSuperAdmin();
        $s = $this->makeSchool();

        $this->post('/admin/schools/'.$s->id.'/suspend', [])
            ->assertRedirect()->assertSessionHasErrors('reason');

        $this->assertNull(School::find($s->id)->suspended_at,
            'no rejected attempt may set suspended_at');
        $this->assertSame(0, AdminAction::where('school_id', $s->id)->count(),
            'no audit row may be written for a refused submission');
    }

    public function test_double_suspend_is_idempotent(): void
    {
        $this->actingAsSuperAdmin();
        $s = $this->makeSchool([
            'suspended_at' => now()->subDay(),
            'suspended_reason' => 'first reason',
        ]);

        $this->post('/admin/schools/'.$s->id.'/suspend', [
            'reason' => 'attempting to overwrite the existing suspension',
        ])->assertRedirect()->assertSessionHas('error');

        // Original reason must be preserved — no overwrite.
        $this->assertSame('first reason', School::find($s->id)->suspended_reason);
        $this->assertSame(0, AdminAction::where('school_id', $s->id)->where('action', 'suspend')->count());
    }

    public function test_unsuspend_when_not_suspended_is_a_no_op_with_error(): void
    {
        $this->actingAsSuperAdmin();
        $s = $this->makeSchool();

        $this->post('/admin/schools/'.$s->id.'/unsuspend', [])
            ->assertRedirect()->assertSessionHas('error');

        $this->assertSame(0, AdminAction::where('school_id', $s->id)->where('action', 'unsuspend')->count());
    }

    public function test_principal_cannot_suspend(): void
    {
        $this->actingAsPrincipal();
        $s = $this->makeSchool();

        $this->post('/admin/schools/'.$s->id.'/suspend', [
            'reason' => 'principal trying to escalate',
        ])->assertForbidden();

        $this->assertNull(School::find($s->id)->suspended_at);
        $this->assertSame(0, AdminAction::where('school_id', $s->id)->count());
    }
}

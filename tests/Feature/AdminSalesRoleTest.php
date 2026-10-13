<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Jobs\DeliverDueSms;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the narrow `sales` role on the /admin panel.
 *
 * Sales gets:
 *   - dashboard, schools list/create/show
 *   - school approve / reject (KYC)
 *
 * Sales is locked out of:
 *   - sender ID writes (per-school + platform default + bulk)
 *   - suspend / unsuspend
 *   - comp top-up, extend trial, extend period
 *   - school deletion
 *   - the queue dashboard
 *   - chapa sandbox toggle (super-admin only — sandbox bypasses real
 *     payment verification, so it's an ops lever, not a sales action)
 */
class AdminSalesRoleTest extends TestCase
{
    use RefreshDatabase;

    private function platformAdminSchool(): School
    {
        return School::firstOrCreate(['id' => 'platform-admin'], [
            'name' => 'Temhirt Platform',
            'phone' => '0911000000',
            'license_number' => 'PLATFORM',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'school',
        ]);
    }

    private function actingAsRole(string $role): User
    {
        $this->platformAdminSchool();

        $user = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => 'platform-admin',
            'name' => $role === 'super_admin' ? 'Super Admin' : 'Sales Person',
            'email' => $role.'@example.test',
            'phone' => '0911000999',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => $role,
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
            // Both admin roles must complete TOTP enrollment before any
            // /admin page is reachable; pre-enroll for tests.
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_enabled_at' => now(),
            'created_at' => now(),
        ]);

        $sessionId = Str::random(64);
        SessionRow::create([
            'id' => $sessionId,
            'user_id' => $user->id,
            'expires_at' => now()->addDays(30),
            'last_activity_at' => now(),
        ]);
        $this->withUnencryptedCookie(AuthSchool::SESSION_COOKIE, $sessionId);

        return $user;
    }

    private function makeSchool(): School
    {
        return School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Demo Bole Primary',
            'phone' => '0911000111',
            'license_number' => 'L-DEMO-'.Str::random(4),
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'pending',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14),
        ]);
    }

    public function test_sales_can_reach_admin_dashboard(): void
    {
        $this->actingAsRole('sales');

        $this->get('/admin')->assertOk();
        // ?sort=recent bypasses MySQL FIELD() in the default ordering —
        // SQLite (test driver) doesn't implement FIELD. Production uses
        // MySQL where the default sort works fine.
        $this->get('/admin/schools?sort=recent')->assertOk();
    }

    public function test_sales_can_view_school_create_form(): void
    {
        $this->actingAsRole('sales');

        $this->get('/admin/schools/new')->assertOk();
    }

    public function test_sales_can_approve_school_kyc(): void
    {
        $this->actingAsRole('sales');
        $school = $this->makeSchool();

        $this->post('/admin/schools/'.$school->id.'/verify', [
            'reason' => 'KYC docs verified during sales call on 2026-05-06.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('verified', School::find($school->id)->kyc_status,
            'sales must be able to approve KYC');
    }

    public function test_sales_is_403_on_chapa_sandbox_toggle(): void
    {
        // Sandbox bypasses real-money verification — even though
        // ChapaService::activate now refuses to grant entitlement on
        // sandbox transactions, the flag itself is an ops lever and
        // must be locked to super-admin. Sales attempting to flip it
        // should 403 and leave the school unchanged.
        $this->actingAsRole('sales');
        $school = $this->makeSchool();

        $this->post('/admin/schools/'.$school->id.'/chapa-sandbox', [
            'sandbox' => '1',
            'reason' => 'Trying sandbox flip as sales — must be refused.',
        ])->assertForbidden();

        $this->assertFalse((bool) School::find($school->id)->chapa_sandbox,
            'sales-attempted sandbox flip must leave the school in live mode');
    }

    public function test_sales_is_403_on_sender_id_writes(): void
    {
        $this->actingAsRole('sales');
        $school = $this->makeSchool();

        $this->post('/admin/schools/'.$school->id.'/sender', [
            'sender' => 'BOLE01',
            'reason' => 'Trying to write a sender as sales — must be refused.',
        ])->assertForbidden();

        $this->post('/admin/schools/sender/platform-default', [
            'sender' => 'PLATFRM',
            'reason' => 'Trying to set platform default as sales — must be refused.',
        ])->assertForbidden();

        $this->post('/admin/schools/sender/bulk', [
            'sender' => 'BULK01',
            'school_ids' => [$school->id],
            'reason' => 'Trying bulk sender as sales — must be refused.',
        ])->assertForbidden();
    }

    public function test_sales_is_403_on_suspend_and_unsuspend(): void
    {
        $this->actingAsRole('sales');
        $school = $this->makeSchool();

        $this->post('/admin/schools/'.$school->id.'/suspend', [
            'reason' => 'Trying to suspend as sales — must be refused.',
        ])->assertForbidden();

        $this->post('/admin/schools/'.$school->id.'/unsuspend')->assertForbidden();
    }

    public function test_comp_topup_kicks_delivery_of_cap_deferred_sms(): void
    {
        // Cap-deferred rows become sendable the moment credit lands; the
        // hourly sweep is too slow, so the top-up dispatches a pass.
        Queue::fake([DeliverDueSms::class]);
        $this->actingAsRole('super_admin');
        $school = $this->makeSchool();

        $this->post('/admin/schools/'.$school->id.'/comp-topup', [
            'credits' => 500,
            'reason' => 'Goodwill credit after the outage.',
        ])->assertRedirect();

        $this->assertSame(500, (int) $school->fresh()->sms_topup_balance);
        Queue::assertPushed(DeliverDueSms::class);
    }

    public function test_sales_is_403_on_comp_topup_and_plan_extensions(): void
    {
        $this->actingAsRole('sales');
        $school = $this->makeSchool();

        $this->post('/admin/schools/'.$school->id.'/comp-topup', [
            'credits' => 1000,
            'reason' => 'Trying comp top-up as sales — must be refused.',
        ])->assertForbidden();

        $this->post('/admin/schools/'.$school->id.'/extend-trial', [
            'days' => 7,
            'reason' => 'Trying trial extension as sales — must be refused.',
        ])->assertForbidden();

        $this->post('/admin/schools/'.$school->id.'/extend-period', [
            'days' => 30,
            'reason' => 'Trying period extension as sales — must be refused.',
        ])->assertForbidden();
    }

    public function test_sales_is_403_on_school_deletion(): void
    {
        $this->actingAsRole('sales');
        $school = $this->makeSchool();

        $this->delete('/admin/schools/'.$school->id, [
            'reason' => 'Trying delete as sales — must be refused.',
            'confirm_name' => $school->name,
        ])->assertForbidden();

        $this->assertNotNull(School::find($school->id),
            'sales-attempted delete must leave the school intact');
    }

    public function test_sales_is_403_on_queue_dashboard(): void
    {
        $this->actingAsRole('sales');

        $this->get('/admin/queue')->assertForbidden();
        $this->post('/admin/queue/retry')->assertForbidden();
        $this->post('/admin/queue/forget')->assertForbidden();
    }

    public function test_super_admin_keeps_full_access(): void
    {
        // Sanity — the new middleware split must not lock the founder
        // out of any of their endpoints.
        $this->actingAsRole('super_admin');
        $school = $this->makeSchool();

        $this->get('/admin')->assertOk();
        // ?sort=recent bypasses MySQL FIELD() in the default ordering —
        // SQLite (test driver) doesn't implement FIELD. Production uses
        // MySQL where the default sort works fine.
        $this->get('/admin/schools?sort=recent')->assertOk();
        $this->get('/admin/schools/'.$school->id)->assertOk();
        $this->get('/admin/queue')->assertOk();
    }
}

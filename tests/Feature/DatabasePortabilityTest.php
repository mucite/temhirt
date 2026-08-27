<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\SmsMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Smoke coverage for the pages and tasks that carry hand-written SQL.
 *
 * Prod runs MySQL and the suite runs SQLite, so a MySQL-only construct
 * passes review, passes in production, and fails nowhere anybody looks.
 * Two shipped that way and were only found by accident:
 *
 *   - chargeTopupOverage floored the balance with GREATEST(), which
 *     SQLite doesn't have. The top-up deduction had no test at all.
 *   - /admin/schools ordered by FIELD(kyc_status, ...), also MySQL-only
 *     — and it was the DEFAULT sort, so the admin landing page threw on
 *     any non-MySQL connection. Nothing in tests/ touched the route.
 *
 * These tests exist to execute that SQL, not to assert business rules.
 * A 200 here means the statement parsed and ran on a second engine. If
 * you add raw SQL to one of these paths, this is what catches it.
 */
class DatabasePortabilityTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsSuperAdmin(): User
    {
        School::firstOrCreate(['id' => 'platform-admin'], [
            'name' => 'Temhirt Platform', 'phone' => '0911000000',
            'license_number' => 'PLATFORM', 'region' => 'Addis Ababa',
            'city' => 'Addis', 'kyc_status' => 'verified', 'plan' => 'school',
        ]);

        $admin = User::create([
            'id' => (string) Str::uuid(), 'school_id' => 'platform-admin',
            'name' => 'Platform Admin', 'email' => 'portability@example.test',
            'phone' => '0911000999', 'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'super_admin', 'phone_verified_at' => now(),
            'email_verified_at' => now(),
            // Super-admins are bounced to /admin/security until TOTP is on.
            'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled_at' => now(),
            'created_at' => now(),
        ]);

        $sessionId = Str::random(64);
        SessionRow::create([
            'id' => $sessionId, 'user_id' => $admin->id,
            'expires_at' => now()->addDays(30), 'last_activity_at' => now(),
        ]);
        $this->withUnencryptedCookie(AuthSchool::SESSION_COOKIE, $sessionId);

        return $admin;
    }

    /** A school with billable SMS history, so the aggregates see rows. */
    private function schoolWithHistory(string $kyc, string $plan = 'school'): School
    {
        $school = School::create([
            'id' => (string) Str::uuid(), 'name' => 'School '.Str::random(4),
            'phone' => '0911000111', 'license_number' => 'L-'.Str::random(4),
            'region' => 'Addis Ababa', 'city' => 'Addis', 'kyc_status' => $kyc,
            'plan' => $plan, 'sms_sender' => 'TEMHIRT', 'sms_topup_balance' => 500,
            'trial_ends_at' => $plan === 'trial' ? now()->addDays(5) : null,
            'current_period_end' => $plan === 'trial' ? null : now()->addDays(20),
            'created_at' => now()->subDays(10),
        ]);

        $rows = [];
        foreach (['sent', 'delivered', 'failed', 'scheduled'] as $i => $status) {
            $rows[] = [
                'id' => (string) Str::uuid(), 'school_id' => $school->id,
                'recipient_name' => 'Parent', 'recipient_phone' => '091177700'.$i,
                'body' => 'ሰላም! — Temhirt', 'segments' => 2, 'type' => 'absent',
                'status' => $status, 'created_at' => now()->subHours($i),
            ];
        }
        SmsMessage::insert($rows);

        return $school;
    }

    /**
     * Every sort branch on /admin/schools. The default ('urgent') is the
     * one that used FIELD(); the others are plain orderBy but are cheap
     * to cover while we're here.
     */
    public function test_admin_schools_list_renders_under_every_sort(): void
    {
        $this->actingAsSuperAdmin();
        $this->schoolWithHistory('pending');
        $this->schoolWithHistory('verified');
        $this->schoolWithHistory('rejected', 'trial');

        // No ?sort= at all — exercises the default branch, which is what
        // threw "no such function: FIELD".
        $this->get('/admin/schools')->assertOk();

        foreach (['urgent', 'recent', 'oldest', 'name'] as $sort) {
            $this->get('/admin/schools?sort='.$sort)->assertOk();
        }

        // The KYC filter tabs run their own grouped count query.
        foreach (['pending', 'verified', 'rejected'] as $filter) {
            $this->get('/admin/schools?status='.$filter)->assertOk();
        }

        $this->get('/admin/schools?q=School')->assertOk();
    }

    /**
     * The remaining raw-SQL-heavy admin screens: the overview runs the
     * six-month CASE WHEN buckets plus the per-school cap aggregate, the
     * detail page runs a status roll-up, and the queue monitor groups the
     * jobs table.
     */
    public function test_admin_dashboards_render(): void
    {
        $this->actingAsSuperAdmin();
        $school = $this->schoolWithHistory('verified');

        $this->get('/admin')->assertOk();
        $this->get('/admin/schools/'.$school->id)->assertOk();
        $this->get('/admin/queue')->assertOk();
    }

    /**
     * The retention prune deletes with a LIMIT. MySQL supports that
     * directly; SQLite only via a rowid subquery, which Laravel's grammar
     * emits for us — but only as long as nobody replaces the builder call
     * with a raw statement.
     */
    public function test_sms_retention_prune_deletes_in_batches(): void
    {
        $school = $this->schoolWithHistory('verified');

        $old = [];
        for ($i = 0; $i < 8; $i++) {
            $old[] = [
                'id' => (string) Str::uuid(), 'school_id' => $school->id,
                'recipient_name' => 'Parent', 'recipient_phone' => '0911666000',
                'body' => 'old', 'segments' => 1, 'type' => 'absent', 'status' => 'sent',
                'created_at' => now()->subDays(config('services.sms.retention_days') + 30),
            ];
        }
        SmsMessage::insert($old);

        $cutoff = now()->subDays(config('services.sms.retention_days'));
        $deleted = SmsMessage::where('created_at', '<', $cutoff)->limit(5)->delete();

        $this->assertSame(5, $deleted, 'LIMIT on DELETE must be honoured, not ignored');
        $this->assertSame(3, SmsMessage::where('created_at', '<', $cutoff)->count());
    }

    /**
     * db:size reads information_schema, which only MySQL has. It should
     * say so rather than surfacing a QueryException.
     */
    public function test_db_size_command_declines_on_non_mysql_drivers(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'test suite driver');

        Artisan::call('db:size');

        $this->assertStringContainsString('information_schema', Artisan::output());
    }
}

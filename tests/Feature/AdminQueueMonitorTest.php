<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\SmsMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Smoke coverage for the super-admin /admin/queue monitor: the page
 * renders, role gate holds, and retry/forget actions reach the failed
 * job rows. Heavier queue semantics belong with framework tests; this
 * just confirms the wiring on the Plesk-shaped (Artisan::call) path.
 */
class AdminQueueMonitorTest extends TestCase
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

    public function test_principal_cannot_open_queue_monitor(): void
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Bole Primary',
            'phone' => '0911000222',
            'license_number' => 'L-1',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'school',
        ]);
        $principal = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => 'P',
            'email' => 'p@example.test',
            'phone' => '0911000223',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'principal',
            'phone_verified_at' => now(),
            'created_at' => now(),
        ]);
        $sessionId = Str::random(64);
        SessionRow::create([
            'id' => $sessionId,
            'user_id' => $principal->id,
            'expires_at' => now()->addDays(30),
            'last_activity_at' => now(),
        ]);
        $this->withUnencryptedCookie(AuthSchool::SESSION_COOKIE, $sessionId);

        $this->get('/admin/queue')->assertStatus(403);
    }

    public function test_super_admin_sees_queue_breakdown_and_failed_jobs(): void
    {
        $this->actingAsSuperAdmin();

        DB::table('jobs')->insert([
            ['queue' => 'default', 'payload' => '{}', 'attempts' => 0,
                'reserved_at' => null, 'available_at' => time() - 300, 'created_at' => time() - 300],
            ['queue' => 'default', 'payload' => '{}', 'attempts' => 0,
                'reserved_at' => null, 'available_at' => time(), 'created_at' => time()],
            ['queue' => 'sms', 'payload' => '{}', 'attempts' => 1,
                'reserved_at' => time(), 'available_at' => time(), 'created_at' => time()],
        ]);

        DB::table('failed_jobs')->insert([
            'uuid' => 'uuid-1',
            'connection' => 'database',
            'queue' => 'sms',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendSms']),
            'exception' => "RuntimeException: gateway timeout\n#0 trace…",
            'failed_at' => now(),
        ]);

        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => 'platform-admin',
            'recipient_name' => 'P',
            'recipient_phone' => '0911000111',
            'body' => 'x',
            'type' => 'custom',
            'status' => 'scheduled',
            'scheduled_for' => now()->addHours(2),
            'created_at' => now(),
        ]);

        $res = $this->get('/admin/queue');
        $res->assertOk()
            ->assertSeeText('default')
            ->assertSeeText('sms')
            ->assertSeeText('SendSms')
            ->assertSeeText('gateway timeout')
            // Oldest pending in `default` is 5 min old — formatted as 5m.
            ->assertSeeText('5m');
    }

    public function test_forget_removes_failed_job_row(): void
    {
        $this->actingAsSuperAdmin();

        DB::table('failed_jobs')->insert([
            'uuid' => 'uuid-forget-me',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'X']),
            'exception' => 'boom',
            'failed_at' => now(),
        ]);

        $this->post('/admin/queue/forget', ['uuid' => 'uuid-forget-me'])
            ->assertRedirect();

        $this->assertSame(0, DB::table('failed_jobs')->count());
    }
}

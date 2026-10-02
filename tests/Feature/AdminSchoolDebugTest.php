<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\SmsMessage;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the per-school live debug panel.
 *
 * The panel surfaces session IDs, gateway error strings, raw payment
 * refs and the school's whole audit trail in one view — super-admin
 * only. Sales must 403 even though it has access to the rest of the
 * school detail page.
 */
class AdminSchoolDebugTest extends TestCase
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
            'name' => $role.' user',
            'email' => $role.'@example.test',
            'phone' => '0911000999',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => $role,
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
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
            'name' => 'Bole Primary',
            'phone' => '0911000111',
            'license_number' => 'L-DEBUG-'.Str::random(4),
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);
    }

    public function test_super_admin_can_open_debug_panel(): void
    {
        $this->actingAsRole('super_admin');
        $school = $this->makeSchool();

        // Seed a few rows so the panel has content to render — also
        // exercises the queries (recent SMS, pending sub).
        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'recipient_phone' => '0911000222',
            'recipient_name' => 'Parent',
            'type' => 'absent',
            'status' => 'failed',
            'body' => 'Test body',
            'error_message' => 'sms.error.refused',
            'provider_error' => 'Recipient is on the do-not-disturb list',
            'created_at' => now(),
        ]);
        Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'pending',
            'created_at' => now(),
        ]);

        $this->get('/admin/schools/'.$school->id.'/debug')
            ->assertOk()
            ->assertSee($school->name)
            ->assertSee('0911000222')
            // The error column must run error_message through __() — the
            // raw key sms.error.refused becomes "Refused by SMS provider…"
            ->assertSee('Refused by SMS provider', false)
            // Operators also see the provider's verbatim reason.
            ->assertSee('Recipient is on the do-not-disturb list');
    }

    public function test_sales_is_403_on_debug_panel(): void
    {
        $this->actingAsRole('sales');
        $school = $this->makeSchool();

        $this->get('/admin/schools/'.$school->id.'/debug')->assertForbidden();
    }

    public function test_principal_is_blocked_from_debug_panel(): void
    {
        // A principal pasting the URL must hit the same admin gate as
        // any other non-admin attempt.
        $ctx = $this->actingAsPrincipal();

        $this->get('/admin/schools/'.$ctx['school']->id.'/debug')->assertForbidden();
    }
}

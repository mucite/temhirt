<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * `php artisan admin:create <email> [--name=...] [--phone=...] [--password=...] [--super]`
 * provisions a new admin-panel user under the platform-admin school.
 *
 * Defaults to the narrow `sales` role. `--super` opts into super-admin.
 * This test pins down the validation paths and the happy-path side
 * effects so a future refactor doesn't silently weaken the
 * admin-creation guarantees.
 */
class AdminCreateCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Seed the platform-admin school so the FK on users.school_id resolves.
     * Matches what PlatformAdminSeeder writes; we don't run the seeder
     * itself because that also creates a default super-admin user we'd
     * have to work around in the unique-email assertions.
     */
    protected function setUp(): void
    {
        parent::setUp();

        School::firstOrCreate(['id' => 'platform-admin'], [
            'name' => 'Temhirt Platform',
            'phone' => '0911000000',
            'plan' => 'trial',
            'trial_ends_at' => now()->addYears(99),
            'kyc_status' => 'verified',
            'license_number' => 'PLATFORM',
            'region' => 'Addis Ababa',
            'city' => 'Addis Ababa',
        ]);
    }

    public function test_creates_super_admin_when_super_flag_set(): void
    {
        $this->artisan('admin:create', [
            'email' => 'helen@easymaz.et',
            '--name' => 'Helen / BD',
            '--phone' => '0911555444',
            '--password' => 'fixed-test-pass-12chars',
            '--super' => true,
        ])->assertSuccessful();

        $u = User::where('email', 'helen@easymaz.et')->first();
        $this->assertNotNull($u);
        $this->assertSame('super_admin', $u->role);
        $this->assertSame('platform-admin', $u->school_id,
            'super-admin must land in the platform-admin tenant — not the caller school');
        $this->assertNotNull($u->phone_verified_at, 'admin-created users skip phone OTP');
        $this->assertNotNull($u->email_verified_at);
        $this->assertTrue(Hash::check('fixed-test-pass-12chars', $u->password_hash));
    }

    public function test_defaults_to_sales_role(): void
    {
        // Without --super, the command must create a sales user — that's
        // the deliberate design (super-admin requires explicit opt-in so
        // a typo can't accidentally provision full access).
        $this->artisan('admin:create', [
            'email' => 'sales@easymaz.et',
            '--name' => 'Sales Person',
            '--phone' => '0911555444',
            '--password' => 'fixed-test-pass-12chars',
        ])->assertSuccessful();

        $u = User::where('email', 'sales@easymaz.et')->first();
        $this->assertNotNull($u);
        $this->assertSame('sales', $u->role,
            'no --super flag must yield a sales user, not super_admin');
        $this->assertSame('platform-admin', $u->school_id);
    }

    public function test_normalizes_phone_to_canonical_form(): void
    {
        // Mirrors what the signup form does — accepting "0911 555 444"
        // typed with spaces and storing the canonical leading-zero
        // form. Without this an admin user couldn't receive their own
        // OTP if they ever needed one.
        $this->artisan('admin:create', [
            'email' => 'spaced@easymaz.et',
            '--name' => 'Spaced',
            '--phone' => '0911 555 444',
            '--password' => 'fixed-test-pass-12chars',
        ])->assertSuccessful();

        $u = User::where('email', 'spaced@easymaz.et')->first();
        $this->assertSame('0911555444', $u->phone);
    }

    public function test_refuses_duplicate_email(): void
    {
        $this->artisan('admin:create', [
            'email' => 'dup@easymaz.et',
            '--name' => 'First',
            '--phone' => '0911555444',
            '--password' => 'fixed-test-pass-12chars',
        ])->assertSuccessful();

        // Second invocation with the same email must NOT silently
        // overwrite the password (a partial promotion would be the
        // worst kind of silent escalation). Refuse and require a new
        // email.
        $this->artisan('admin:create', [
            'email' => 'dup@easymaz.et',
            '--name' => 'Second',
            '--phone' => '0922666555',
            '--password' => 'different-pass-12chars',
        ])->assertFailed();

        $u = User::where('email', 'dup@easymaz.et')->first();
        $this->assertSame('First', $u->name, 'first-write wins; the second call is a no-op');
        $this->assertTrue(Hash::check('fixed-test-pass-12chars', $u->password_hash),
            'an existing admin account must NOT have its password silently rotated');
    }

    public function test_rejects_invalid_email_and_phone_and_short_password(): void
    {
        // Each of these should refuse with exit code 1 and write no row.
        // Bundled into one test because the failure paths are tiny and
        // the per-validation assertions are identical (no row, error
        // exit). Splitting would be ceremony.
        $bad = [
            ['email' => 'not-an-email', '--name' => 'Test', '--phone' => '0911555444', '--password' => 'fixed-test-pass-12chars'],
            ['email' => 'ok@easymaz.et', '--name' => 'Test', '--phone' => '91x', '--password' => 'fixed-test-pass-12chars'],
            ['email' => 'ok@easymaz.et', '--name' => 'Test', '--phone' => '0911555444', '--password' => 'short'],
        ];
        foreach ($bad as $args) {
            $this->artisan('admin:create', $args)->assertFailed();
        }

        // No invalid attempt may have written a row.
        $this->assertSame(0, User::where('school_id', 'platform-admin')->whereIn('role', ['super_admin', 'sales'])->count());
    }

    public function test_generates_temp_password_when_not_supplied(): void
    {
        // Without --password the command auto-generates a 16-char temp
        // and prints it once. We can't easily assert what was printed,
        // but we CAN assert the user was created and that the row's
        // password_hash isn't an empty string (would indicate the
        // generator silently failed).
        $this->artisan('admin:create', [
            'email' => 'genpw@easymaz.et',
            '--name' => 'Auto',
            '--phone' => '0911555444',
        ])->assertSuccessful();

        $u = User::where('email', 'genpw@easymaz.et')->first();
        $this->assertNotNull($u);
        $this->assertNotEmpty($u->password_hash);
        // The generated value isn't deterministic; just confirm a known
        // wrong password doesn't validate (would mean the hash was
        // corrupted or seeded with a literal).
        $this->assertFalse(Hash::check('changeme123', $u->password_hash));
    }
}

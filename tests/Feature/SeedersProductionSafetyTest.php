<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\PlatformAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Production-safety guarantees for the seeders. Two distinct concerns
 * live here: (1) demo data (Bole Primary + fake parent phone numbers)
 * MUST NOT land in a live DB even if an operator runs the wrong
 * artisan command, (2) the platform-admin seed reads INITIAL_* env
 * vars so production credentials never default to changeme123.
 */
class SeedersProductionSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_refuses_to_run_in_production(): void
    {
        // Force the production environment for this test only. The
        // app-instance flag is what app()->environment() reads, so
        // we override it directly rather than mucking with APP_ENV
        // (RefreshDatabase has already booted the test app at this point).
        $this->app->detectEnvironment(fn () => 'production');

        // Instantiate + run() directly. Going through $this->seed()
        // routes via Artisan db:seed which prompts for "are you sure?"
        // when APP_ENV=production — that interaction is irrelevant to
        // the safety guarantee under test.
        (new DemoSeeder)->run();

        // No fake school, no fake principal, no fake students.
        $this->assertSame(0, School::where('id', 'demo-school')->count(),
            'a directly-called DemoSeeder under APP_ENV=production must not insert the demo school');
        $this->assertSame(0, User::where('email', 'hiwot@boleprimary.et')->count());
        $this->assertSame(0, User::where('email', 'head@boleprimary.et')->count());
        $this->assertSame(0, User::where('email', 'teacher@boleprimary.et')->count());
    }

    public function test_platform_admin_seeder_uses_initial_env_vars(): void
    {
        // Production deploy fills these in .env BEFORE the first seed
        // run; the seeder reads them and stamps the row. Re-seeding
        // never overwrites an existing super-admin's password — the
        // first write wins, even if INITIAL_ADMIN_PASSWORD changes
        // later. Pin both behaviours here.
        $this->setInitialAdminEnv([
            'INITIAL_ADMIN_EMAIL' => 'founder@easymaz.et',
            'INITIAL_ADMIN_PASSWORD' => 'initial-prod-password',
            'INITIAL_ADMIN_NAME' => 'Founder',
            'INITIAL_ADMIN_PHONE' => '0911999000',
        ]);

        (new PlatformAdminSeeder)->run();

        $admin = User::where('id', 'platform-admin-user')->first();
        $this->assertNotNull($admin);
        $this->assertSame('founder@easymaz.et', $admin->email,
            'INITIAL_ADMIN_EMAIL drives the seeded super-admin email');
        $this->assertSame('Founder', $admin->name);
        $this->assertSame('0911999000', $admin->phone);
        $this->assertSame('super_admin', $admin->role);
        $this->assertTrue(Hash::check('initial-prod-password', $admin->password_hash),
            'first seed writes the env-supplied password — not the changeme123 default');

        // Re-seeding with a DIFFERENT password must not silently rotate
        // the existing admin's password. Idempotency means "no surprise
        // credential rotation when redeploying."
        $this->setInitialAdminEnv(['INITIAL_ADMIN_PASSWORD' => 'different-on-redeploy']);
        (new PlatformAdminSeeder)->run();
        $admin->refresh();
        $this->assertTrue(Hash::check('initial-prod-password', $admin->password_hash),
            're-seed must not overwrite the existing super-admin password');
    }

    public function test_database_seeder_skips_demo_in_production(): void
    {
        // The intended production path: `php artisan db:seed` runs
        // DatabaseSeeder, which calls PlatformAdminSeeder (always)
        // and gates DemoSeeder behind a non-production check. After
        // a prod seed, only the super-admin user + platform-admin
        // school must exist.
        $this->app->detectEnvironment(fn () => 'production');

        (new DatabaseSeeder)->run();

        $this->assertSame(1, School::count(),
            'production seed must produce exactly one school (the platform-admin row)');
        $this->assertSame(1, User::count(),
            'production seed must produce exactly one user (the super-admin)');
        $this->assertSame('super_admin', User::first()->role);
        $this->assertSame('platform-admin', School::first()->id);
    }

    protected function tearDown(): void
    {
        // Reset env vars we set so other tests aren't surprised.
        foreach (['INITIAL_ADMIN_EMAIL', 'INITIAL_ADMIN_PASSWORD', 'INITIAL_ADMIN_NAME', 'INITIAL_ADMIN_PHONE'] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
        parent::tearDown();
    }

    /**
     * Write env vars via every channel phpdotenv may read from. Laravel's
     * `env()` repository can be built with or without the putenv adapter
     * depending on init order; setting $_ENV and $_SERVER too guarantees
     * the seeder's `env()` call sees the value regardless.
     */
    private function setInitialAdminEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }
}

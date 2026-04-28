<?php

namespace Database\Seeders;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seeds the platform super-admin. Always safe to run — production OR dev.
 *
 * Honors two env vars to avoid baking a known-default credential into prod:
 *   INITIAL_ADMIN_EMAIL    — defaults to admin@temhirt.et
 *   INITIAL_ADMIN_PASSWORD — defaults to "changeme123" but should be set
 *                            in .env on first deploy so the founder logs in
 *                            with a strong password from the very first day.
 *
 * Idempotent: re-running this seeder won't overwrite an existing super-admin
 * (it uses updateOrCreate keyed on the platform-admin row id).
 */
class PlatformAdminSeeder extends Seeder
{
    public function run(): void
    {
        // Dedicated platform-only school row so the FK on users stays
        // NOT NULL without polluting any real school's tenant scope.
        $platformSchoolId = 'platform-admin';
        School::updateOrCreate(['id' => $platformSchoolId], [
            'name' => 'Temhirt Platform',
            'phone' => '0913988297',
            'address' => '—',
            'plan' => 'trial',
            // The platform-admin school is synthetic — super-admins
            // never visit /dashboard for it — but a non-null
            // trial_ends_at keeps BillingGate's invariants clean
            // (state='trial_active' implies a real countdown).
            'trial_ends_at' => now()->addYears(99),
            'kyc_status' => 'verified',
        ]);

        $email = strtolower((string) (env('INITIAL_ADMIN_EMAIL') ?: 'admin@temhirt.et'));
        $password = (string) (env('INITIAL_ADMIN_PASSWORD') ?: 'changeme123');

        // Only update the password on FIRST seed — re-running shouldn't
        // clobber a password the founder already changed via the UI.
        $existing = User::where('id', 'platform-admin-user')->first();
        $payload = [
            'school_id' => $platformSchoolId,
            'name' => 'Platform Admin',
            'email' => $email,
            'phone' => '0913988297',
            'role' => 'super_admin',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
        ];
        if (! $existing) {
            $payload['password_hash'] = Hash::make($password);
        }

        User::updateOrCreate(['id' => 'platform-admin-user'], $payload);

        // Surface the credentials only on first creation. Subsequent runs
        // print a "skipped — already exists" line so the founder isn't
        // tempted to read a real password back from CI logs.
        if ($existing) {
            $this->command?->info("Super admin already exists: $email (password unchanged)");
        } else {
            $this->command?->info("Super admin: $email / $password");
            if ($password === 'changeme123') {
                $this->command?->warn('⚠ Default password seeded. Change it via /admin/account immediately.');
            }
        }
    }
}

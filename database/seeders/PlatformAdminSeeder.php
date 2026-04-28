<?php

namespace Database\Seeders;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seeds the platform super-admin. Idempotent — re-running won't overwrite
 * an existing admin's password.
 *
 * Configurable via .env:
 *   INITIAL_ADMIN_EMAIL     (default: admin@temhirt.et)
 *   INITIAL_ADMIN_PASSWORD  (default: changeme123, first seed only)
 *   INITIAL_ADMIN_NAME      (default: Platform Admin)
 *   INITIAL_ADMIN_PHONE     (default: 0900000000 placeholder)
 */
class PlatformAdminSeeder extends Seeder
{
    public function run(): void
    {
        $schoolId = 'platform-admin';
        $userId = 'platform-admin-user';

        $existingUser = User::where('id', $userId)->first();
        $existingSchool = School::find($schoolId);

        $email = strtolower((string) (env('INITIAL_ADMIN_EMAIL') ?: 'admin@temhirt.et'));
        $password = (string) (env('INITIAL_ADMIN_PASSWORD') ?: 'changeme123');
        $name = trim((string) env('INITIAL_ADMIN_NAME', ''))
            ?: ($existingUser->name ?? 'Platform Admin');
        $phone = trim((string) env('INITIAL_ADMIN_PHONE', ''))
            ?: ($existingUser->phone ?? $existingSchool?->phone ?? '0900000000');

        School::updateOrCreate(['id' => $schoolId], [
            'name' => 'Temhirt Platform',
            'phone' => $phone,
            'address' => '—',
            'plan' => 'trial',
            'trial_ends_at' => now()->addYears(99),
            'kyc_status' => 'verified',
        ]);

        $payload = [
            'school_id' => $schoolId,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'role' => 'super_admin',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
        ];
        if (! $existingUser) {
            $payload['password_hash'] = Hash::make($password);
        }

        User::updateOrCreate(['id' => $userId], $payload);

        if ($existingUser) {
            $this->command?->info("Super admin: $email (name=$name, phone=$phone, password unchanged)");
        } else {
            $this->command?->info("Super admin: $email / $password (name=$name, phone=$phone)");
            if ($password === 'changeme123') {
                $this->command?->warn('⚠ Default password seeded — change it via /admin/account.');
            }
            if ($phone === '0900000000') {
                $this->command?->warn('⚠ INITIAL_ADMIN_PHONE not set — placeholder seeded.');
            }
        }
    }
}

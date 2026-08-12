<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Models\User;
use App\Support\EthiopianPhone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Create an admin-panel user (super-admin or sales).
 *
 * Defaults to `sales` so super-admin requires the explicit `--super` flag
 * (a typo can't accidentally provision a full-access account). The user
 * is attached to the internal `platform-admin` school row that AuthSchool
 * special-cases (no tenant scoping for these accounts).
 *
 * First login forces TOTP enrollment via the admin middleware — the
 * password set here is only valid until /admin/security is completed.
 *
 *   php artisan admin:create sales@temhirt.com --name="Edelawit Ashagre" --phone=0961012166
 *   php artisan admin:create founder@temhirt.com --super --name="Founder Name" --phone=0911000000
 *
 * Idempotent on email: re-running with an existing email refuses rather
 * than silently overwriting (avoids accidental password resets).
 */
class AdminCreate extends Command
{
    /**
     * Signature kept short on purpose. Long option descriptions inline
     * (with `>=`, parentheses, etc.) trip Symfony Console's parser; the
     * details live in the class docblock above and the per-option help
     * methods below instead.
     */
    protected $signature = 'admin:create
        {email : Email address for the new admin user}
        {--name= : Display name}
        {--phone= : Login phone in Ethiopian format}
        {--password= : Initial password, 12 chars or more}
        {--super : Create a super-admin instead of sales}';

    protected $description = 'Create a super-admin or sales user for the /admin panel';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Email '{$email}' isn't valid.");

            return 1;
        }

        if (User::where('email', $email)->exists()) {
            $this->error("A user with email {$email} already exists. Refusing to overwrite.");

            return 1;
        }

        $role = $this->option('super') ? 'super_admin' : 'sales';
        $name = trim((string) $this->option('name'))
            ?: ($role === 'super_admin' ? 'Platform Admin' : 'Sales');

        $phoneRaw = trim((string) $this->option('phone'));
        $phone = $phoneRaw !== '' ? EthiopianPhone::normalize($phoneRaw) : null;
        if ($phoneRaw !== '' && $phone === null) {
            $this->error("Phone '{$phoneRaw}' doesn't look like a valid Ethiopian number.");

            return 1;
        }

        $password = (string) $this->option('password');
        $generated = $password === '';
        if ($generated) {
            $password = Str::password(16, true, true, false);
        }
        if (strlen($password) < 12) {
            $this->error('Password must be at least 12 characters.');

            return 1;
        }

        // Make sure the platform-admin school row exists — every User row
        // has a school_id FK. PlatformAdminSeeder creates it on install;
        // bail with a clear hint if it's missing on a fresh dev DB.
        if (! School::find('platform-admin')) {
            $this->error('platform-admin school row missing. Run `php artisan db:seed --class=PlatformAdminSeeder` first.');

            return 1;
        }

        User::create([
            'id' => (string) Str::uuid(),
            'school_id' => 'platform-admin',
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password_hash' => Hash::make($password),
            'role' => $role,
            'phone_verified_at' => $phone ? now() : null,
            'email_verified_at' => now(),
            'created_at' => now(),
        ]);

        $this->info("Created {$role} user: {$email}");
        $this->line("Name:  {$name}");
        if ($phone) {
            $this->line("Phone: {$phone}");
        }
        if ($generated) {
            $this->warn('Generated password (share once, then have them rotate it):');
            $this->line("  {$password}");
        } else {
            $this->line('Password: (set from --password option)');
        }
        $this->line('First login: must enroll in 2FA at /admin/security before any other admin page is reachable.');

        return 0;
    }
}

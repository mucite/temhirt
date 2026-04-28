<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Top-level seeder. Always seeds the platform super-admin (safe in any
 * environment) and only seeds the demo school when NOT in production.
 *
 * Production deploys can run `php artisan db:seed --force` confidently —
 * no demo students or fake principals will land in the live database.
 *
 * Need a different combination? Call seeders by class directly:
 *   php artisan db:seed --class=PlatformAdminSeeder   # admin only
 *   php artisan db:seed --class=DemoSeeder            # demo only
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Always: the platform super-admin who runs the business.
        $this->call(PlatformAdminSeeder::class);

        // Production refusal: demo data in prod would mean a fake school
        // ("Bole Primary") and student rows with placeholder parent
        // phone numbers — both real-world risks (SMS could get sent,
        // analytics dashboards muddied). Skip.
        if (app()->environment('production')) {
            $this->command?->info('Production environment — skipping demo seed.');

            return;
        }

        $this->call(DemoSeeder::class);
    }
}

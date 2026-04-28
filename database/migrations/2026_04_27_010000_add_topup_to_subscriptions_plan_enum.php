<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Extend subscriptions.plan to accept 'topup_1k' (one-time SMS top-up
 * bundles). Without this, Chapa's pre-create row hits the enum and
 * MySQL truncates "topup_1k" → "" causing INSERTs to fail with
 * SQLSTATE[01000] Data truncated.
 *
 * Plain ALTER TABLE on an enum is the cleanest path; doctrine/dbal
 * (which Laravel's Blueprint::change() needs) doesn't support enum
 * round-tripping reliably, so we do raw SQL on both up and down.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement(
            "ALTER TABLE subscriptions MODIFY COLUMN plan
             ENUM('school', 'starter', 'standard', 'pro', 'basic', 'topup_1k') NOT NULL"
        );
    }

    public function down(): void
    {
        // Reverting requires zero rows referencing 'topup_1k', otherwise
        // MySQL truncates them to ''. Wipe top-up rows first so the down()
        // path is clean if a developer ever rolls back during dev.
        DB::table('subscriptions')->where('plan', 'topup_1k')->delete();
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement(
            "ALTER TABLE subscriptions MODIFY COLUMN plan
             ENUM('school', 'starter', 'standard', 'pro', 'basic') NOT NULL"
        );
    }
};

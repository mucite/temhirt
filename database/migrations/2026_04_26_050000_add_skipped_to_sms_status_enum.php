<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Promote "skipped" to a first-class SMS status.
 *
 * Why: the Sunday quiet-hours block and the anti-spam policy were both
 * writing rows with status='failed' + a special error_message prefix —
 * but those aren't failures, they're "we declined to send on purpose."
 * Calling them failed misled principals into thinking the gateway was
 * broken, and forced the UI to derive a "skipped" badge from string
 * matching against error_message.
 *
 * After this migration:
 *   - skipped → policy block (quiet hours, anti-spam, daily cap)
 *   - failed  → real gateway/transport error
 *   - sent    → handed to the gateway successfully
 *
 * Existing rows that match the old "skipped-as-failed" shape are
 * backfilled to status='skipped' so historical data lines up with the
 * new chip/tile semantics.
 *
 * NOTE: ALTER TABLE … MODIFY ENUM is MySQL-specific. SQLite would need
 * its own dance, but this app is MySQL-only (config/database.php).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sms_messages MODIFY COLUMN status ENUM('pending','sent','delivered','failed','skipped') NOT NULL DEFAULT 'pending'");
        }

        // Backfill: every previously-failed row whose error_message starts
        // with "Skipped" or "SMS not sent" was actually a policy block.
        // Promote them to status='skipped' so the new chips show the
        // correct totals from history. Backfill is portable SQL so it
        // runs on any driver.
        DB::table('sms_messages')
            ->where('status', 'failed')
            ->where(function ($q) {
                $q->where('error_message', 'like', 'Skipped%')
                    ->orWhere('error_message', 'like', 'SMS not sent%');
            })
            ->update(['status' => 'skipped']);
    }

    public function down(): void
    {
        // Reverse the backfill first so the enum can shrink without
        // orphan values.
        DB::table('sms_messages')
            ->where('status', 'skipped')
            ->update(['status' => 'failed']);

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sms_messages MODIFY COLUMN status ENUM('pending','sent','delivered','failed') NOT NULL DEFAULT 'pending'");
        }
    }
};

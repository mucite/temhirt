<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add 'cancelled' status to sms_messages.
 *
 * Why: scheduled SMS could only end one of three ways once the deferral
 * system shipped — sent / failed / skipped (cross-day stale). There was
 * no path for a principal to undo a scheduled row before the worker
 * fires it. Compose an announcement at 22:00 ("school closed Friday"),
 * realise the date is wrong at 23:00, and there was nothing to do but
 * wait for the wrong message to land in 700 parent inboxes at 06:00.
 *
 * The audit-trail-friendly choice is a new terminal state: 'cancelled'.
 * Keeps the row + body + scheduled_for visible in the log so the
 * principal can prove "I tried to send X, then explicitly cancelled it",
 * which 'skipped' (anti-spam / cross-day) would muddy.
 *
 * MySQL-only ALTER ENUM, mirrors the previous 'scheduled' migration.
 * No backfill — every existing row's status remains valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sms_messages MODIFY COLUMN status ENUM('pending','sent','delivered','failed','skipped','scheduled','cancelled') NOT NULL DEFAULT 'pending'");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            // Promote any cancelled rows to skipped before the enum
            // shrinks; the alternative is letting a bad value silently
            // survive a rollback.
            DB::table('sms_messages')->where('status', 'cancelled')->update(['status' => 'skipped']);
            DB::statement("ALTER TABLE sms_messages MODIFY COLUMN status ENUM('pending','sent','delivered','failed','skipped','scheduled') NOT NULL DEFAULT 'pending'");
        }
    }
};

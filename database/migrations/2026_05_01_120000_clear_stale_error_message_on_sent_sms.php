<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backfill: every status='sent' row before this point may carry the
 * old deferral reason in error_message ("Held until 17:00 so parents
 * read it when the student is home.", "Outside the daily SMS window
 * (06:00–21:00).", etc). Pre-fix, /sms-log rendered any non-empty
 * error_message in red — making successful deferred deliveries look
 * like partial failures.
 *
 * The fix in code (commit ce9daf4) clears error_message on every
 * 'sent' transition going forward; this migration cleans up the
 * existing rows that already shipped without that. Idempotent — re-
 * running just sets the column to NULL again.
 *
 * Down: no-op. We're not restoring stale text we deliberately
 * cleared; the deferral reason is no longer interesting once the
 * row sent successfully.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sms_messages')
            ->where('status', 'sent')
            ->whereNotNull('error_message')
            ->update(['error_message' => null]);
    }

    public function down(): void
    {
        // intentional no-op
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add 'scheduled' status + scheduled_for column to sms_messages.
 *
 * Why: previously, an SMS that hit the daily quiet window (06:00–17:30
 * Addis) got refused permanently with status='skipped'. The principal
 * had to remember to come back the next morning and re-send the
 * announcement / re-save attendance. That's friction the school
 * experienced as "the product is fighting me".
 *
 * New behaviour: if the only blocker is the daily after-hours window
 * (Sunday and billing-inactive still refuse hard), SmsService writes
 * status='scheduled' + scheduled_for=next_window_open. A scheduled
 * task in routes/console.php walks the due rows during the window and
 * fires the gateway. The principal sees "Saved · :count parents will
 * receive the SMS at 6 AM" — same outcome, no second action needed.
 *
 * - status enum gains 'scheduled'
 * - scheduled_for nullable timestamp (when the row should fire)
 * - composite index on (status, scheduled_for) for the every-five-min
 *   sweep query: ".. WHERE status = 'scheduled' AND scheduled_for <= ?"
 *
 * Backfill is a no-op — existing 'skipped' rows stay 'skipped'. They
 * were either anti-spam (cooldown / daily cap, not deferable) or
 * pre-this-feature after-hours blocks. Re-firing year-old after-hours
 * messages today would be wrong; let them remain frozen in the audit.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sms_messages MODIFY COLUMN status ENUM('pending','sent','delivered','failed','skipped','scheduled') NOT NULL DEFAULT 'pending'");
        }

        Schema::table('sms_messages', function (Blueprint $t) {
            $t->timestamp('scheduled_for')->nullable()->after('sent_at');
            $t->index(['status', 'scheduled_for'], 'sms_status_scheduled_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropIndex('sms_status_scheduled_idx');
            $t->dropColumn('scheduled_for');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            // Promote any in-flight scheduled rows to skipped before the
            // enum shrinks — they wouldn't be reachable by a worker on
            // the rolled-back schema and would confuse the audit if left
            // pointing at a value the column no longer accepts.
            DB::table('sms_messages')->where('status', 'scheduled')->update(['status' => 'skipped']);
            DB::statement("ALTER TABLE sms_messages MODIFY COLUMN status ENUM('pending','sent','delivered','failed','skipped') NOT NULL DEFAULT 'pending'");
        }
    }
};

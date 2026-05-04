<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StudentsController::sendTuitionRemindersBulk pre-filters the bulk
 * dispatch list through:
 *
 *   SELECT related_id FROM sms_messages
 *   WHERE school_id = ?
 *     AND type = 'fee'
 *     AND related_id IN (...overdue student ids...)
 *     AND status IN ('sent','delivered','pending','scheduled')
 *     AND created_at >= now() - 24h
 *
 * The existing sms_school_type_idx covers the (school_id, type) prefix
 * but the database still scans every fee row in that school to filter
 * the IN list and the status set. As sms_messages grows past a few
 * thousand rows per school the cooldown lookup runs on every "remind
 * all overdue" click and gets slower with the table.
 *
 * Add a composite that lets MySQL go straight to the relevant rows by
 * (school_id, type, related_id), then filter status in-place. Status
 * sits last because IN(...) on a small enum doesn't benefit much from
 * being part of the index key — the prefix narrows the row set first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->index(
                ['school_id', 'type', 'related_id', 'status'],
                'sms_cooldown_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropIndex('sms_cooldown_idx');
        });
    }
};

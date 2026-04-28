<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compound indexes that let MySQL satisfy "filter by chip + sort by
 * created_at desc" without a filesort.
 *
 * The SMS log page does:
 *
 *   SELECT * FROM sms_messages
 *   WHERE school_id = ? AND status = ?
 *   ORDER BY created_at DESC LIMIT 50
 *
 * (and the same with `type` instead of `status`). With only the
 * existing (school_id, status) and (school_id, type) indexes, MySQL
 * filters via the index but then has to sort the matched rows in
 * memory — a filesort that grows with school SMS volume.
 *
 * Adding the third column (created_at) lets the planner walk the
 * index in reverse and stream the page directly. At ~228K rows for a
 * typical 10-school deployment that's the difference between a few
 * milliseconds and a hundred-plus.
 *
 * Two indexes, two filter chips. Combined-chip filters (status AND
 * type at once) still fall back to the previous indexes plus a small
 * in-memory filter — rare path, not worth a four-column index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->index(['school_id', 'status', 'created_at'], 'sms_school_status_created_idx');
            $t->index(['school_id', 'type', 'created_at'], 'sms_school_type_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropIndex('sms_school_status_created_idx');
            $t->dropIndex('sms_school_type_created_idx');
        });
    }
};

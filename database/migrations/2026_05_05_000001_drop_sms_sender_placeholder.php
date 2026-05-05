<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retire the legacy literal-string default on schools.sms_sender. The
 * column was created NOT NULL with a sentinel default value that was
 * treated as the canonical "not configured" marker — sending it as a
 * literal sender ID to AfroMessage gets a generic rejection that's
 * hard to diagnose.
 *
 * Switch to the conventional NULL-as-unset model: alter the column to
 * nullable with no default, then null any legacy rows still carrying
 * the sentinel. SmsService refuses every send with
 * sms.error.senderNotAllocated when resolution returns null, so admins
 * MUST allocate either a per-school sender (admin → schools → {school})
 * or the platform-wide one (admin → schools → platform-default) before
 * any SMS goes out.
 *
 * One-way migration: we do not restore the legacy sentinel on rollback.
 * The senderNotAllocated path is now the only correct behaviour for an
 * unallocated school, and any rollback path would have to either
 * re-introduce the bad default or break NOT NULL — both are wrong.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Order matters: the column was created NOT NULL with a sentinel
        // default, so UPDATE … = NULL fails until the schema is altered.
        // Alter first to make NULL acceptable, then back-fill the
        // sentinel rows in a second statement.
        Schema::table('schools', function (Blueprint $t) {
            $t->string('sms_sender', 64)->nullable()->default(null)->change();
        });

        DB::table('schools')->where('sms_sender', 'SCHOOL')->update(['sms_sender' => null]);
    }

    public function down(): void
    {
        // No-op. See class docblock — restoring the legacy sentinel would
        // re-introduce the AfroMessage rejection bug this migration
        // exists to fix.
    }
};

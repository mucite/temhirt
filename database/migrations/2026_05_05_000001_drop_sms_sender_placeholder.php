<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retire the 'SCHOOL' placeholder for schools.sms_sender. The column was
 * created NOT NULL DEFAULT 'SCHOOL', and 'SCHOOL' was treated as the
 * canonical "not configured" marker — leaking the placeholder to
 * AfroMessage as a literal sender ID, which AfroMessage refuses with a
 * generic "rejected" reply that's hard to diagnose.
 *
 * Switch to the conventional NULL-as-unset model: existing 'SCHOOL'
 * rows are NULLed in place, the column is altered to nullable with no
 * default, and SmsService refuses every send with sms.error.senderNotAllocated
 * when resolution returns null. New schools land at NULL until a platform
 * admin allocates a sender ID on /admin/schools.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Order matters: the column was created NOT NULL DEFAULT 'SCHOOL'
        // by the original schools migration. Trying to UPDATE … = NULL
        // before the schema is altered fails with "Column 'sms_sender'
        // cannot be null". Alter first to make NULL acceptable, then
        // back-fill the placeholder rows in a second statement.
        Schema::table('schools', function (Blueprint $t) {
            $t->string('sms_sender', 64)->nullable()->default(null)->change();
        });

        DB::table('schools')->where('sms_sender', 'SCHOOL')->update(['sms_sender' => null]);
    }

    public function down(): void
    {
        // Reverse order: re-fill any NULLs with the placeholder before
        // re-imposing the NOT NULL DEFAULT 'SCHOOL' constraint.
        DB::table('schools')->whereNull('sms_sender')->update(['sms_sender' => 'SCHOOL']);

        Schema::table('schools', function (Blueprint $t) {
            $t->string('sms_sender', 64)->default('SCHOOL')->change();
        });
    }
};

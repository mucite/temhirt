<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Make schools.sms_sender nullable. NULL is the canonical
 * "not configured" signal — resolution falls through to the
 * platform-admin row's column, then env-driven config. SmsService
 * refuses every send with sms.error.senderNotAllocated when no
 * layer holds a real value, so admins MUST allocate either a
 * per-school sender (admin → schools → {school}) or the platform-wide
 * one (admin → schools → platform-default) before any SMS goes out.
 *
 * Existing rows carrying a sentinel value from a prior schema are
 * nulled in the same migration. One-way: rolling back would
 * re-introduce the silent-rejection bug this migration fixes.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Order matters: alter first to make NULL acceptable, then
        // back-fill any rows still carrying the prior sentinel.
        Schema::table('schools', function (Blueprint $t) {
            $t->string('sms_sender', 64)->nullable()->default(null)->change();
        });

        DB::table('schools')->where('sms_sender', 'SCHOOL')->update(['sms_sender' => null]);
    }

    public function down(): void
    {
        // No-op. See class docblock.
    }
};

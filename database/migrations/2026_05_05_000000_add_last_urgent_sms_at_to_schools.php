<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anchor for the urgent-per-student rate limit. Updated to now() each
 * time a staff member sends an urgent SMS to a parent; the controller
 * compares (now - last_urgent_sms_at) against
 * services.sms.urgent_min_interval_minutes to gate the next send.
 *
 * Living on the schools row (not derived from sms_messages) is a
 * deliberate choice: a single-column read at compose time is much
 * cheaper than scanning the audit log, and the rate limit is a
 * courtesy guardrail, not a security control — a brief reset on the
 * rare deploy that loses cache wouldn't matter here, but cache is
 * also not durable. Persistent column splits the difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->timestamp('last_urgent_sms_at', 3)->nullable()->after('topup_purchased_at');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->dropColumn('last_urgent_sms_at');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grace window for the Chapa checkout flow.
 *
 * Why: AuthSchool kills any session whose `last_activity_at` is older than
 * IDLE_MINUTES (30 by default). The Chapa flow — open hosted page, type
 * card, wait for OTP SMS, type code, bank confirms, redirect back — runs
 * past 30 min more often than you'd think on Ethiopian mobile networks,
 * so principals were getting bounced to login on return and seeing their
 * 9,000 ETB payment land on a /login page with no clue why.
 *
 * BillingController::startCheckout stamps `chapa_checkout_until` to
 * now + 90 min; AuthSchool skips the idle check while it's in the future.
 * Nothing else touches it — it expires naturally and falls back to the
 * normal idle window.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('sessions', function (Blueprint $t) {
            $t->dateTime('chapa_checkout_until', 3)->nullable()->after('last_activity_at');
        });
    }

    public function down(): void
    {
        Schema::table('sessions', function (Blueprint $t) {
            $t->dropColumn('chapa_checkout_until');
        });
    }
};

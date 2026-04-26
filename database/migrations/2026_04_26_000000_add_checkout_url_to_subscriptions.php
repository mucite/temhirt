<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persist Chapa's `checkout_url` on the pending subscription row.
 *
 * Why: previously the URL was returned by ChapaService::initialize() and
 * thrown away after the redirect. If a teacher started a 9,000 ETB
 * checkout and got distracted (lost network, closed tab, etc.) they had
 * no way to resume — clicking Subscribe again created a brand-new pending
 * row + new Chapa session, so over time we'd accumulate dead pending
 * rows and the principal would have multiple half-open Chapa tabs.
 *
 * Storing the URL lets BillingController::startCheckout reuse the same
 * Chapa session if it's still within Chapa's link window (~1h), and a
 * scheduled job cancels any pending rows past that window.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $t) {
            // Chapa's checkout URLs are signed and can be long; 500 is well over
            // the longest we've seen and matches the size we use elsewhere for
            // URL-bearing columns.
            $t->string('checkout_url', 500)->nullable()->after('provider_ref');
            $t->dateTime('checkout_expires_at', 3)->nullable()->after('checkout_url');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $t) {
            $t->dropColumn(['checkout_url', 'checkout_expires_at']);
        });
    }
};

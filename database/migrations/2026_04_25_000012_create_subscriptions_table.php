<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscriptions — one row per Chapa transaction (school plans + one-shot
 * topup_1k bundles). Persists checkout_url so a half-finished checkout
 * flow can resume the same Chapa session within Chapa's link window
 * instead of stacking new pending rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->string('id', 128)->primary();    // tx_ref from Chapa
            $t->string('school_id', 36);
            $t->enum('plan', ['school', 'starter', 'standard', 'pro', 'basic', 'topup_1k']);
            $t->double('amount');
            $t->string('currency', 8)->default('ETB');
            $t->enum('status', ['pending', 'paid', 'failed', 'cancelled'])->default('pending');
            $t->string('provider_ref', 200)->nullable();
            // Chapa hosted-checkout URL + when it expires (Chapa session
            // window ~1h). Reused on resume; nulled-out by a sweep job
            // when expired.
            $t->string('checkout_url', 500)->nullable();
            $t->dateTime('checkout_expires_at', 3)->nullable();
            $t->dateTime('period_end', 3)->nullable();
            $t->string('initiated_by', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();
            $t->dateTime('paid_at', 3)->nullable();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->foreign('initiated_by')->references('id')->on('users')->nullOnDelete();
            $t->index('school_id', 'subs_school_idx');
            $t->index('status', 'subs_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};

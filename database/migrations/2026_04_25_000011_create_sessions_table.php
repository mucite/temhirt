<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * App sessions. last_activity_at drives the IDLE_MINUTES idle-kick;
 * chapa_checkout_until is a 90-min grace window so a slow Chapa OTP
 * flow doesn't bounce the principal to /login mid-payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id', 128)->primary();
            $t->string('user_id', 36);
            $t->dateTime('expires_at', 3);
            $t->dateTime('last_activity_at', 3)->nullable();
            $t->dateTime('chapa_checkout_until', 3)->nullable();

            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->index('user_id', 'sessions_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schools', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('name');
            $t->string('phone', 20);
            $t->string('address')->nullable();
            $t->string('sms_sender', 64)->default('SCHOOL');
            $t->enum('plan', ['trial', 'school', 'starter', 'standard', 'pro', 'basic'])->default('trial');
            $t->dateTime('trial_ends_at', 3)->nullable();
            $t->dateTime('current_period_end', 3)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schools');
    }
};

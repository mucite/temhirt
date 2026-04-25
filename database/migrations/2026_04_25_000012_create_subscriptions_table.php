<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->string('id', 128)->primary();    // tx_ref from Chapa
            $t->string('school_id', 36);
            $t->enum('plan', ['school', 'starter', 'standard', 'pro', 'basic']);
            $t->double('amount');
            $t->string('currency', 8)->default('ETB');
            $t->enum('status', ['pending', 'paid', 'failed', 'cancelled'])->default('pending');
            $t->string('provider_ref', 200)->nullable();
            $t->dateTime('period_end', 3)->nullable();
            $t->string('initiated_by', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();
            $t->dateTime('paid_at', 3)->nullable();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->foreign('initiated_by')->references('id')->on('users')->nullOnDelete();
            $t->index('school_id', 'subs_school_idx');
            $t->index('status',    'subs_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};

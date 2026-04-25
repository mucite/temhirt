<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('id', 128)->primary();    // the token, sent in SMS
            $t->string('user_id', 36);
            $t->dateTime('expires_at', 3);
            $t->dateTime('used_at', 3)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->index('user_id', 'prt_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_tokens');
    }
};

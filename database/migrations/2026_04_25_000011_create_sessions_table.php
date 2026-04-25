<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id', 128)->primary();
            $t->string('user_id', 36);
            $t->dateTime('expires_at', 3);

            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->index('user_id', 'sessions_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
    }
};

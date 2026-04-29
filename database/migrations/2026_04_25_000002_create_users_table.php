<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('name');
            $t->string('email', 320);
            $t->string('phone', 20)->nullable();
            $t->string('password_hash');
            // 'super_admin' was added by 2026_04_25_260000 on MySQL via
            // ALTER. Including it in the original CREATE keeps the
            // SQLite test environment (which can't widen CHECK
            // constraints without a table rebuild) in sync — same set
            // of valid roles either way.
            $t->enum('role', ['teacher', 'principal', 'admin', 'super_admin'])->default('teacher');
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->unique('email', 'users_email_unique');
            $t->index('school_id', 'users_school_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};

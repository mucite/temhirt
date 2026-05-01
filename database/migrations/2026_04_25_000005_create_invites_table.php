<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Teacher invites. Token = primary key (the link the principal shares).
 * Soft-cancel keeps a row instead of deleting so a principal can answer
 * "who cancelled this invite?" later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invites', function (Blueprint $t) {
            $t->string('id', 128)->primary();    // the link token
            $t->string('school_id', 36);
            $t->string('email', 320);
            $t->string('name');
            $t->enum('role', ['teacher', 'principal'])->default('teacher');
            $t->string('invited_by', 36)->nullable();
            $t->dateTime('accepted_at', 3)->nullable();
            $t->dateTime('cancelled_at', 3)->nullable();
            $t->string('cancelled_by', 36)->nullable();
            $t->dateTime('expires_at', 3);
            $t->text('assigned_classes')->nullable(); // JSON array
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->foreign('invited_by')->references('id')->on('users')->nullOnDelete();
            $t->foreign('cancelled_by')->references('id')->on('users')->nullOnDelete();
            $t->index('school_id', 'invites_school_idx');
            $t->index('email', 'invites_email_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invites');
    }
};

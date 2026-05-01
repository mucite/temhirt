<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Announcements with a two-step send: a row is born 'draft' (no SMS
 * dispatched yet) and flips to 'sent' on confirm. Lets the principal
 * preview the rendered SMS body before parents actually receive it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('class_id', 36)->nullable();   // null = school-wide
            $t->string('title');
            $t->text('body');
            $t->enum('type', ['event', 'holiday', 'exam', 'general'])->default('general');
            $t->enum('status', ['draft', 'sent'])->default('draft');
            $t->timestamp('sent_at', 3)->nullable();
            $t->integer('sent_count')->default(0);
            $t->string('created_by', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->foreign('class_id')->references('id')->on('classes')->nullOnDelete();
            $t->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $t->index('school_id', 'announcements_school_idx');
            // List orders by created_at within a school; pure school_id
            // forces a sort, the composite removes it.
            $t->index(['school_id', 'created_at'], 'announcements_school_created_idx');
            $t->index('class_id', 'announcements_class_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};

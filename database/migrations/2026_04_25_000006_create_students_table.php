<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Students — one row per child. tuition_overdue is a denormalised flag
 * computed from tuition_periods (the source of truth); kept here so all
 * existing filter queries (`->where('tuition_overdue', true)`) still
 * resolve via index.
 *
 * Unique (school_id, name, parent_phone) closes the TOCTOU race in
 * StudentsController::import — two parallel imports of overlapping
 * rosters can't both insert the same student.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('students', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('class_id', 36);
            $t->string('name');
            $t->string('parent_name');
            $t->string('parent_phone', 20);
            $t->enum('parent_language', ['am', 'en'])->default('am');
            // Tuition: a denormalised "is anything outstanding?" flag.
            // The source of truth is the tuition_periods table; this
            // column is recomputed whenever periods change.
            $t->boolean('tuition_overdue')->default(false);
            $t->string('tuition_note', 200)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->foreign('class_id')->references('id')->on('classes')->cascadeOnDelete();

            $t->index('school_id', 'students_school_idx');
            $t->index('class_id', 'students_class_idx');
            $t->index('parent_phone', 'students_phone_idx');
            // Roster scopes everywhere filter by school+is_active or class+is_active.
            $t->index(['school_id', 'is_active'], 'students_school_active_idx');
            $t->index(['class_id', 'is_active'], 'students_class_active_idx');

            $t->unique(['school_id', 'name', 'parent_phone'], 'students_school_name_phone_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('students');
    }
};

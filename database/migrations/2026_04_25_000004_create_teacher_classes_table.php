<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Many-to-many between teachers and classes, plus the per-class subject
 * scope. NULL/empty subjects = "all subjects" (permissive default for
 * homeroom-style assignments); when populated, the grading flow
 * restricts the teacher's subject picker to this list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_classes', function (Blueprint $t) {
            $t->string('teacher_id', 36);
            $t->string('class_id', 36);
            $t->boolean('is_primary')->default(false);
            $t->json('subjects')->nullable();
            $t->timestamp('created_at', 3)->useCurrent();

            $t->primary(['teacher_id', 'class_id']);
            $t->foreign('teacher_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('class_id')->references('id')->on('classes')->cascadeOnDelete();
            $t->index('teacher_id', 'tc_teacher_idx');
            $t->index('class_id', 'tc_class_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_classes');
    }
};

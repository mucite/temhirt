<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('grades', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('student_id', 36);
            $t->string('class_id', 36);
            $t->string('subject', 100);
            $t->double('score');
            $t->double('max_score')->default(100);
            $t->string('term', 64)->nullable();
            $t->string('recorded_by', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $t->foreign('class_id')->references('id')->on('classes')->cascadeOnDelete();
            $t->foreign('recorded_by')->references('id')->on('users')->nullOnDelete();
            $t->index('student_id', 'grades_student_idx');
            $t->index('class_id',   'grades_class_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grades');
    }
};

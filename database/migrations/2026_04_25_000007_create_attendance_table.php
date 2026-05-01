<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('student_id', 36);
            $t->string('class_id', 36);
            $t->string('date', 10);  // YYYY-MM-DD
            $t->enum('status', ['present', 'absent', 'late']);
            $t->string('marked_by', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $t->foreign('class_id')->references('id')->on('classes')->cascadeOnDelete();
            $t->foreign('marked_by')->references('id')->on('users')->nullOnDelete();
            $t->index('date', 'attendance_date_idx');
            $t->index(['student_id', 'date'], 'attendance_student_date_idx');
            // Dashboard's present/absent counts and AttendanceController::show
            // both filter (class_id, date). This composite covers both.
            $t->index(['class_id', 'date'], 'attendance_class_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance');
    }
};

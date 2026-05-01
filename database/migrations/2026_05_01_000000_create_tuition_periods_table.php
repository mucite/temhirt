<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per period a student owes. The students.tuition_overdue
 * boolean is a derived denormalised flag computed from this table —
 * existing filter queries (`->where('tuition_overdue', true)`) keep
 * working without rewrites; this table is the source of truth and the
 * boolean is recomputed whenever periods change.
 *
 * Why a real table (vs. a free-form note on students):
 *   - A monthly-billing school accumulates state across months
 *     ("April still owed AND May overdue") which a single boolean +
 *     free-form note can't model.
 *   - Bulk operations become honest: "mark all 30 students overdue
 *     for May 2026" → 30 rows; "clear April for these 25 who paid"
 *     closes only April rows, leaving May/June untouched.
 *   - Reminder SMS can list specific periods owed, not a vague
 *     "tuition overdue" with stale free-form context.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tuition_periods', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('student_id', 36);
            // Free-form short label: "Term 1 2026", "April 2026",
            // "ሚያዝያ 2018 EC". Kept text rather than (year, month) struct
            // so EC + GC + term-based schools all model cleanly.
            $t->string('period_label', 64);
            $t->string('note', 200)->nullable();
            $t->timestamp('marked_at', 3);
            // null = still unpaid; non-null = paid, with the timestamp
            // of when the principal cleared it.
            $t->timestamp('cleared_at', 3)->nullable();
            $t->string('cleared_by', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            // Hot index: "for this student, are there any uncleared
            // periods?" drives the recompute of students.tuition_overdue.
            $t->index(['student_id', 'cleared_at'], 'tp_student_cleared_idx');
            $t->index('school_id', 'tp_school_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tuition_periods');
    }
};

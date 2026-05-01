<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Replace the boolean `students.tuition_overdue` flag with a real
 * `tuition_periods` table — one row per period a student owes. The
 * boolean stays on `students` as a derived denormalized flag so all
 * existing filter queries (`->where('tuition_overdue', true)`) keep
 * working without rewrites; the periods table is the source of truth
 * and the boolean is recomputed whenever periods change.
 *
 * Why this is a real fix (vs. a richer free-form note):
 *   - A school billing monthly accumulates state across months
 *     ("April still owed AND May overdue") which a single boolean +
 *     free-form note can't model. Two separate periods → two rows,
 *     each individually clearable as payment lands.
 *   - Bulk operations become honest: "mark all 30 students overdue
 *     for May 2026" inserts 30 period rows; "clear April 2026 for
 *     these 25 who paid" closes only April rows, leaving May/June
 *     untouched.
 *   - Reminder SMS can list the specific periods owed, not a vague
 *     "tuition overdue" with stale free-form context.
 *
 * Backfill: every existing `tuition_overdue=true` student gets one
 * period row labeled with their current `tuition_note` (or
 * 'Outstanding' fallback) so nobody's overdue list disappears on
 * deploy. The boolean column is left in place + still filterable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tuition_periods', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('student_id', 36);
            // Free-form short label for the period: "Term 1 2026",
            // "April 2026", "ሚያዝያ 2018 EC". Kept text rather than
            // (year, month) struct so EC + GC + term-based schools
            // all model cleanly without a leaky abstraction.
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
            // The hot index: "for this student, are there any uncleared
            // periods?" drives the recompute of students.tuition_overdue
            // and the reminder template's listing.
            $t->index(['student_id', 'cleared_at'], 'tp_student_cleared_idx');
            $t->index('school_id', 'tp_school_idx');
        });

        // Backfill — every student currently flagged overdue gets one
        // period row. Label uses the existing tuition_note when set,
        // falls back to 'Outstanding'. Stamps marked_at = the student's
        // updated_at (when available) so the recency surface is sensible.
        // The students table has only created_at (no updated_at), so we
        // stamp marked_at = students.created_at as a reasonable proxy
        // for "when this student was first observed as overdue."
        DB::table('students')
            ->where('tuition_overdue', true)
            ->select(['id', 'school_id', 'tuition_note', 'created_at'])
            ->orderBy('id')
            ->chunk(500, function ($rows) {
                $insert = [];
                foreach ($rows as $s) {
                    $label = trim((string) ($s->tuition_note ?? '')) !== ''
                        ? mb_substr((string) $s->tuition_note, 0, 64)
                        : 'Outstanding';
                    $insert[] = [
                        'id' => (string) Str::uuid(),
                        'school_id' => $s->school_id,
                        'student_id' => $s->id,
                        'period_label' => $label,
                        'note' => null,
                        'marked_at' => $s->created_at ?? now(),
                        'cleared_at' => null,
                        'cleared_by' => null,
                        'created_at' => now(),
                    ];
                }
                if (! empty($insert)) {
                    DB::table('tuition_periods')->insert($insert);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('tuition_periods');
    }
};

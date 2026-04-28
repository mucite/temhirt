<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add a UNIQUE index on (school_id, name, parent_phone) to close the
 * TOCTOU race in StudentsController::import: two principals importing
 * overlapping rosters at the same time could both pre-fetch, both find
 * no duplicate, and both insert. With this constraint MySQL refuses
 * the second insert; the import switches to insertOrIgnore + a
 * post-write reconciliation pass to mark losers as skipped.
 *
 * Pre-flight cleanup: any pre-existing duplicate groups are auto-
 * resolved before the index goes on. Resolution rule:
 *   - Keep the OLDEST row per (school_id, name, parent_phone) group
 *     (ordered by created_at, then id as a stable tie-breaker).
 *   - Repoint dependent rows (attendance, grades, sms_messages) from
 *     the duplicates onto the keeper so no audit-trail history is
 *     lost to the FK CASCADE that would otherwise fire on delete.
 *   - Delete the duplicate students.
 *
 * Earlier versions of this migration aborted on duplicates and asked
 * the operator to clean up by hand. That was overly cautious — the
 * cleanup is deterministic, well-bounded by the duplicate set, and
 * preserves every dependent row. Aborting just stranded prod deploys.
 *
 * If you've manually merged some rows already, this is idempotent —
 * a second run finds no dups and just adds the index.
 */
return new class extends Migration
{
    public function up(): void
    {
        // DML cleanup (atomic across the FK-repoint across three tables).
        // Wrapped so the multi-table UPDATEs + DELETE either all land or
        // none do — leaves no row pointing at a deleted student.
        DB::transaction(function () {
            $this->cleanUpDuplicateStudents();
        });

        // DDL must run OUTSIDE a transaction on MySQL: ALTER TABLE /
        // CREATE INDEX implicitly commit, which then breaks
        // DB::transaction's own commit attempt with "There is no active
        // transaction". SQLite tolerated the inner DDL; MySQL doesn't.
        // Idempotent on re-run: a second invocation finds no duplicates
        // (the cleanup tx already committed) and just adds the index.
        Schema::table('students', function (Blueprint $t) {
            $t->unique(
                ['school_id', 'name', 'parent_phone'],
                'students_school_name_phone_uniq'
            );
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $t) {
            $t->dropUnique('students_school_name_phone_uniq');
        });
    }

    /**
     * Find every (school_id, name, parent_phone) group with > 1 rows,
     * keep the oldest member, repoint FK references onto it, delete
     * the rest. Portable PHP — works on MySQL and SQLite alike.
     */
    private function cleanUpDuplicateStudents(): void
    {
        $groups = DB::table('students')
            ->select('school_id', 'name', 'parent_phone')
            ->groupBy('school_id', 'name', 'parent_phone')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($groups->isEmpty()) {
            return;
        }

        $totalDeleted = 0;
        foreach ($groups as $g) {
            $rows = DB::table('students')
                ->where('school_id', $g->school_id)
                ->where('name', $g->name)
                ->where('parent_phone', $g->parent_phone)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['id']);

            $keepId = $rows->shift()->id;
            $dropIds = $rows->pluck('id')->all();
            if (empty($dropIds)) {
                continue;
            }

            // Repoint FK references first. Without this, the cascade
            // on the FK from attendance / grades / sms_messages would
            // delete the dependent rows when we drop the duplicate
            // student — losing real audit-trail history.
            DB::table('attendance')->whereIn('student_id', $dropIds)
                ->update(['student_id' => $keepId]);
            DB::table('grades')->whereIn('student_id', $dropIds)
                ->update(['student_id' => $keepId]);
            DB::table('sms_messages')->whereIn('related_id', $dropIds)
                ->update(['related_id' => $keepId]);

            $totalDeleted += DB::table('students')->whereIn('id', $dropIds)->delete();
        }

        if ($totalDeleted > 0) {
            // Surface the cleanup so a deploy operator sees what was
            // resolved — silent automation in a migration is uncomfortable.
            echo "[migration] resolved {$groups->count()} duplicate (school, name, phone) group(s); ".
                "kept oldest, repointed history, deleted {$totalDeleted} row(s).\n";
        }
    }
};

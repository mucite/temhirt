<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Grade SMS rows had `related_id` set to the Grade row's UUID, but the
 * SMS log scopes teacher visibility to rows whose `related_id` is in
 * (their students' ids ∪ their announcements' ids). Grade row UUIDs
 * weren't in that set, so a teacher couldn't see their own grade SMS
 * in the audit trail (or in a student's profile SMS history).
 *
 * Going forward, GradesController writes `related_id = student.id`
 * (matches parent notes, attendance, tuition reminders). This migration
 * fixes existing rows so the historical trail aligns.
 *
 * Idempotent: only updates rows whose current related_id resolves to a
 * Grade row; already-fixed rows (related_id pointing at a Student) stay
 * untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        // PHP-side rewrite for portability — works on MySQL, Postgres,
        // SQLite alike, sidestepping UPDATE…JOIN dialect differences.
        DB::table('sms_messages')
            ->where('type', 'grade')
            ->whereNotNull('related_id')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $studentId = DB::table('grades')
                        ->where('id', $row->related_id)
                        ->value('student_id');
                    if ($studentId) {
                        DB::table('sms_messages')
                            ->where('id', $row->id)
                            ->update(['related_id' => $studentId]);
                    }
                }
            });
    }

    public function down(): void
    {
        // No reverse — the original Grade-row UUID is unrecoverable
        // from the rewritten student id (one student maps to many grades).
        // Down() is a no-op rather than a wrong-direction restore.
    }
};

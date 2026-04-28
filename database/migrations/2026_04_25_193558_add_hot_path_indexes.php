<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes covering the actual query shapes the controllers run.
 * Each one is justified by a real call site — no speculative coverage.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Dashboard's present/absent counts and AttendanceController::show
        // existing-row pull both filter (class_id, date). The (date) and
        // (student_id, date) indexes that ship in the original migration
        // don't cover this lookup pattern.
        Schema::table('attendance', function (Blueprint $t) {
            $t->index(['class_id', 'date'], 'attendance_class_date_idx');
        });

        // Roster scopes everywhere filter by school+is_active or class+is_active.
        Schema::table('students', function (Blueprint $t) {
            $t->index(['school_id', 'is_active'], 'students_school_active_idx');
            $t->index(['class_id',  'is_active'], 'students_class_active_idx');
        });

        // Student profile pulls SMS by related_id and the SMS log filters on
        // (school_id, status) and (school_id, type). The single-column
        // status/created_at indexes don't compose well for these.
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->index('related_id', 'sms_related_idx');
            $t->index(['school_id', 'status'], 'sms_school_status_idx');
            $t->index(['school_id', 'type'], 'sms_school_type_idx');
            $t->index(['school_id', 'created_at'], 'sms_school_created_idx');
        });

        // Student profile shows recent grades; settings.grades may filter by
        // class+subject in future. The single-column student_id index already
        // covers most reads but adding created_at lets MySQL skip the sort.
        Schema::table('grades', function (Blueprint $t) {
            $t->index(['student_id', 'created_at'], 'grades_student_created_idx');
            $t->index(['class_id', 'subject'], 'grades_class_subject_idx');
        });

        // Announcements list orders by created_at within a school; the
        // school_id index alone forces a sort.
        Schema::table('announcements', function (Blueprint $t) {
            $t->index(['school_id', 'created_at'], 'announcements_school_created_idx');
            $t->index('class_id', 'announcements_class_idx');
        });
    }

    public function down(): void
    {
        // The class_id FK uses this composite as its covering index (leftmost
        // prefix), so MySQL refuses to drop it while the FK exists. Drop the
        // FK first; re-add it after, and MySQL auto-creates a single-column
        // index on class_id to back it.
        Schema::table('attendance', function (Blueprint $t) {
            $t->dropForeign(['class_id']);
            $t->dropIndex('attendance_class_date_idx');
            $t->foreign('class_id')->references('id')->on('classes')->cascadeOnDelete();
        });
        Schema::table('students', function (Blueprint $t) {
            $t->dropIndex('students_school_active_idx');
            $t->dropIndex('students_class_active_idx');
        });
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropIndex('sms_related_idx');
            $t->dropIndex('sms_school_status_idx');
            $t->dropIndex('sms_school_type_idx');
            $t->dropIndex('sms_school_created_idx');
        });
        Schema::table('grades', function (Blueprint $t) {
            $t->dropIndex('grades_student_created_idx');
            $t->dropIndex('grades_class_subject_idx');
        });
        Schema::table('announcements', function (Blueprint $t) {
            $t->dropIndex('announcements_school_created_idx');
        });
        // Same pattern as the attendance block above: the original
        // create_announcements migration didn't add a single-column
        // index on class_id, so MySQL latched onto announcements_class_idx
        // as the FK's covering index and refuses to drop it while the FK
        // exists. Drop the FK first, drop the index, re-add the FK so
        // MySQL auto-creates a single-column index to back it.
        // Note: announcements.class_id is nullOnDelete (a school-wide
        // announcement has class_id = null), not cascadeOnDelete like
        // attendance — must restore the same constraint shape.
        Schema::table('announcements', function (Blueprint $t) {
            $t->dropForeign(['class_id']);
            $t->dropIndex('announcements_class_idx');
            $t->foreign('class_id')->references('id')->on('classes')->nullOnDelete();
        });
    }
};

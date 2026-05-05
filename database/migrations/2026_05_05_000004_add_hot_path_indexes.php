<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes covering query shapes that surfaced on the hot
 * paths once we walked through the audit at scale (100+ schools, 800
 * students/school):
 *
 *   announcements (school_id, status, sent_at)
 *     AnnouncementsController::index — filters status='sent' and
 *     orders by sent_at DESC, id DESC for cursor pagination. The
 *     existing (school_id, created_at) doesn't help; current plan was
 *     scan-then-sort.
 *
 *   announcements (created_by)
 *     DashboardController checklist — Announcement::where('created_by')
 *     ->exists(). Was a full scan because we never indexed who
 *     authored a row.
 *
 *   sms_messages (school_id, sent_by, created_at)
 *     SmsLogController principal "top senders" panel — group-by
 *     sent_by within the current month, scoped to school. Existing
 *     indexes covered (school_id, status, created_at) but not the
 *     sender axis.
 *
 *   attendance (class_id, date, status)
 *     DashboardController class summary — group-by (date, status)
 *     for the active class. Adding status to the existing
 *     (class_id, date) lets MySQL serve the count from the index
 *     without touching the row.
 *
 *   students (school_id, class_id, is_active)
 *     SmsLogController teacher scope + AnnouncementsController
 *     buildRecipients — narrows on (school_id, class_id) and often
 *     is_active=true. Existing single-column indexes forced the
 *     planner to pick one and filter the rest in memory.
 *
 * All adds are non-blocking on MySQL (online DDL on InnoDB), and
 * none of them change query semantics — pure plan optimisation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $t) {
            $t->index(['school_id', 'status', 'sent_at'], 'announcements_school_status_sent_idx');
            $t->index('created_by', 'announcements_created_by_idx');
        });

        Schema::table('sms_messages', function (Blueprint $t) {
            $t->index(['school_id', 'sent_by', 'created_at'], 'sms_school_sender_created_idx');
        });

        Schema::table('attendance', function (Blueprint $t) {
            $t->index(['class_id', 'date', 'status'], 'attendance_class_date_status_idx');
        });

        Schema::table('students', function (Blueprint $t) {
            $t->index(['school_id', 'class_id', 'is_active'], 'students_school_class_active_idx');
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $t) {
            $t->dropIndex('announcements_school_status_sent_idx');
            $t->dropIndex('announcements_created_by_idx');
        });

        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropIndex('sms_school_sender_created_idx');
        });

        Schema::table('attendance', function (Blueprint $t) {
            $t->dropIndex('attendance_class_date_status_idx');
        });

        Schema::table('students', function (Blueprint $t) {
            $t->dropIndex('students_school_class_active_idx');
        });
    }
};

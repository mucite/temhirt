<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Single audit table for every SMS the platform ever queues, sends,
 * skips, schedules, or cancels. Status semantics:
 *   - pending    → queued, not yet handed to gateway
 *   - sent       → handed to gateway successfully
 *   - delivered  → gateway confirmed delivery (when supported)
 *   - failed     → real gateway/transport error
 *   - skipped    → policy block (anti-spam, daily cap)
 *   - scheduled  → after-hours; deferred to next window via cron
 *   - cancelled  → principal explicitly cancelled before fire
 *
 * Type values include 'note' (per-parent note from a teacher) and the
 * original five (absent / grade / announce / fee / welcome / custom).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_messages', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('recipient_name');
            $t->string('recipient_phone', 20);
            $t->text('body');
            $t->enum('type', ['absent', 'grade', 'announce', 'fee', 'welcome', 'custom', 'note']);
            $t->enum('status', [
                'pending', 'sent', 'delivered', 'failed', 'skipped', 'scheduled', 'cancelled',
            ])->default('pending');
            $t->string('provider_ref', 128)->nullable();
            $t->string('error_message', 512)->nullable();
            $t->string('related_id', 36)->nullable();
            $t->string('sent_by', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();
            $t->dateTime('sent_at', 3)->nullable();
            $t->timestamp('scheduled_for')->nullable();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->foreign('sent_by')->references('id')->on('users')->nullOnDelete();

            $t->index('school_id', 'sms_school_idx');
            $t->index('status', 'sms_status_idx');
            $t->index('created_at', 'sms_created_idx');
            $t->index('recipient_phone', 'sms_recipient_phone_idx');
            $t->index('related_id', 'sms_related_idx');
            $t->index('sent_by', 'sms_sent_by_idx');
            // Hot-path filter+sort on the SMS log: filter by chip
            // (status or type) + ORDER BY created_at desc.
            $t->index(['school_id', 'status'], 'sms_school_status_idx');
            $t->index(['school_id', 'type'], 'sms_school_type_idx');
            $t->index(['school_id', 'created_at'], 'sms_school_created_idx');
            $t->index(['school_id', 'status', 'created_at'], 'sms_school_status_created_idx');
            $t->index(['school_id', 'type', 'created_at'], 'sms_school_type_created_idx');
            // Cron sweep: WHERE status='scheduled' AND scheduled_for <= now().
            $t->index(['status', 'scheduled_for'], 'sms_status_scheduled_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};

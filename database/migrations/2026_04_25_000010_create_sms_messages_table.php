<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sms_messages', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('recipient_name');
            $t->string('recipient_phone', 20);
            $t->text('body');
            $t->enum('type', ['absent', 'grade', 'announce', 'fee', 'welcome', 'custom']);
            $t->enum('status', ['pending', 'sent', 'delivered', 'failed'])->default('pending');
            $t->string('provider_ref', 128)->nullable();
            $t->string('error_message', 512)->nullable();
            $t->string('related_id', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();
            $t->dateTime('sent_at', 3)->nullable();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->index('school_id', 'sms_school_idx');
            $t->index('status', 'sms_status_idx');
            $t->index('created_at', 'sms_created_idx');
            $t->index('recipient_phone', 'sms_recipient_phone_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};

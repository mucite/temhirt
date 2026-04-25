<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            // Who initiated this SMS — null for system-generated sends
            // (cron jobs, future automation). nullOnDelete preserves the
            // audit trail when a teacher is later removed from the school.
            $t->string('sent_by', 36)->nullable()->after('related_id');
            $t->foreign('sent_by')->references('id')->on('users')->nullOnDelete();
            $t->index('sent_by', 'sms_sent_by_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropForeign(['sent_by']);
            $t->dropIndex('sms_sent_by_idx');
            $t->dropColumn('sent_by');
        });
    }
};

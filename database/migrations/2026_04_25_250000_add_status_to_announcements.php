<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $t) {
            // Two-step send: a row is born as 'draft' (no SMS dispatched
            // yet) then flips to 'sent' on confirm. Lets the principal
            // preview the rendered SMS body before parents actually receive
            // it — catching typos before 300 phones buzz.
            $t->enum('status', ['draft', 'sent'])->default('draft')->after('type');
            $t->timestamp('sent_at', 3)->nullable()->after('status');
        });
        // Backfill: every existing row was historically auto-sent — mark
        // it as such so the index/dedupe queries treat history correctly.
        DB::table('announcements')->update([
            'status'  => 'sent',
            'sent_at' => DB::raw('created_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $t) {
            $t->dropColumn(['status', 'sent_at']);
        });
    }
};

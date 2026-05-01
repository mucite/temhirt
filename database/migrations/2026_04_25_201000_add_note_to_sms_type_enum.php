<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Schema::table()->enum() can't widen an existing enum cleanly on
        // MySQL; raw ALTER is the simplest path. Keeps the same NOT NULL
        // posture as the original column. SQLite has no real ENUM type —
        // the original column is a VARCHAR there — so this is a no-op
        // outside production. Test runs use SQLite in :memory:.
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE sms_messages
            MODIFY type ENUM('absent','grade','announce','fee','welcome','custom','note') NOT NULL");
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::table('sms_messages')->where('type', 'note')->update(['type' => 'custom']);
        DB::statement("ALTER TABLE sms_messages
            MODIFY type ENUM('absent','grade','announce','fee','welcome','custom') NOT NULL");
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions', function (Blueprint $t) {
            $t->dateTime('last_activity_at', 3)->nullable()->after('expires_at');
        });
        // Backfill existing rows so their first request after deploy doesn't
        // immediately get logged out for being "stale forever."
        DB::table('sessions')->whereNull('last_activity_at')->update(['last_activity_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('sessions', function (Blueprint $t) {
            $t->dropColumn('last_activity_at');
        });
    }
};

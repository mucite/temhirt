<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            // Grade levels the school teaches, e.g. ["1","2","3","4","5"].
            // When empty, /settings/classes falls back to free-text grade entry.
            $t->json('grade_levels')->nullable()->after('subjects');

            // Section labels, e.g. ["A","B","C"]. Same shape across grades —
            // schools that have only A in some grades just don't create those
            // classes; this stays a simple flat list.
            $t->json('sections')->nullable()->after('grade_levels');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->dropColumn(['grade_levels', 'sections']);
        });
    }
};

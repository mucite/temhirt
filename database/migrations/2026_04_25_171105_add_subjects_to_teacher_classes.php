<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('teacher_classes', function (Blueprint $t) {
            // Subjects this teacher is responsible for IN THIS CLASS.
            // NULL/empty array means "all subjects" (permissive default for
            // existing rows). When populated, the grading flow restricts
            // the teacher's subject picker to this list.
            $t->json('subjects')->nullable()->after('is_primary');
        });
    }

    public function down(): void
    {
        Schema::table('teacher_classes', function (Blueprint $t) {
            $t->dropColumn('subjects');
        });
    }
};

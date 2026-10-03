<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One attendance row per child per day. Without it a child moved between
 * classes mid-morning could be marked twice for the same date, and two
 * concurrent saves could both insert. The save path now replaces the
 * child's row for the day in any class, which this index backs up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance', function (Blueprint $t) {
            $t->unique(['student_id', 'date'], 'attendance_student_date_uniq');
        });
    }

    public function down(): void
    {
        Schema::table('attendance', function (Blueprint $t) {
            $t->dropUnique('attendance_student_date_uniq');
        });
    }
};

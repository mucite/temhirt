<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-school list of weekdays that are "class days" — the only days when
 * attendance is meaningful and absent-alert SMS goes out.
 *
 * Why: previously every weekday was treated the same. The attendance page
 * defaulted everyone to "absent" on Saturday and Sunday, which is wrong
 * for the typical Ethiopian private school (Mon–Fri only, sometimes
 * Mon–Sat). It also meant a teacher poking the page on a weekend could
 * blast absent SMS to every parent.
 *
 * Stored as a JSON array of integers matching Carbon's dayOfWeek
 * (0=Sunday, 1=Monday, … 6=Saturday). Default is [1,2,3,4,5] — most
 * schools nationwide. Schools that run a six-day week tick Saturday in
 * Settings → School.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->json('class_days')->nullable()->after('sections');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->dropColumn('class_days');
        });
    }
};

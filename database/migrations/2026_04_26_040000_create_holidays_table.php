<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-school list of off-dates that aren't on the regular weekly schedule —
 * Easter, Christmas, Eid, Meskel, Adwa Victory, plus per-school dates
 * (parent-teacher day, in-service training, exam prep day).
 *
 * Why a table instead of a JSON column on schools: a year of holidays can
 * be ~25 rows per school; querying "is :date a holiday" needs to be fast,
 * and de-dupe / per-row deletion is cleaner with rows than JSON splice.
 *
 * The unique index makes "the principal added the same date twice" a
 * no-op at the DB level. The composite (school_id, date) covers both the
 * uniqueness check and the lookup pattern from School::isClassDay().
 *
 * Calendar mix in Ethiopia is messy: Ethiopian Orthodox + Muslim moveable
 * + secular fixed dates + per-school events. We deliberately don't try
 * to seed defaults — the principal pastes their year planner once, then
 * forgets about it. Far less drift than tracking three calendars in code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('date', 10);              // YYYY-MM-DD, gregorian
            $t->string('name', 100)->nullable(); // e.g. "Easter", "Meskel" — purely for display
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->unique(['school_id', 'date'], 'holidays_school_date_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};

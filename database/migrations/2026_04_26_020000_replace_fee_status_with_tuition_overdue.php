<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replace the unused fee_status enum (paid|unpaid|partial) with a single
 * tuition_overdue boolean + free-text tuition_note.
 *
 * Why: Temhirt is a communication app, not a school accounting system.
 * Tracking who-paid-what-amount-when belongs in the school's Excel/
 * accountant. What this app needs is a single bit per student — "this
 * kid has unpaid tuition right now" — so the principal can blast SMS
 * reminders to those parents. The previous enum was vestigial: nothing
 * read it meaningfully, the default was "unpaid" so 100% of students
 * sat in that state, and the dashboard tile counted noise.
 *
 * The two new columns:
 *   - tuition_overdue: BOOL, defaults false. Admin flips it manually.
 *   - tuition_note:    nullable string(200). Optional context the SMS
 *     template will append ("owes Term 1 + Term 2", "see receipt").
 *
 * Data migration: every existing fee_status was either the default
 * 'unpaid' (meaningless) or untouched seed data. We do NOT migrate
 * unpaid → overdue, because that would mark every student as overdue
 * and blast SMS reminders the moment a principal hits the new bulk-send
 * button. Start everyone clean — principals will mark the actually-
 * overdue students themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $t) {
            $t->boolean('tuition_overdue')->default(false)->after('parent_language');
            $t->string('tuition_note', 200)->nullable()->after('tuition_overdue');
        });

        Schema::table('students', function (Blueprint $t) {
            $t->dropColumn('fee_status');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $t) {
            $t->enum('fee_status', ['paid', 'unpaid', 'partial'])
                ->default('unpaid')->after('parent_language');
        });

        // Best-effort restore: anyone marked overdue maps back to 'unpaid'.
        DB::statement("UPDATE students SET fee_status = 'unpaid' WHERE tuition_overdue = 1");
        DB::statement("UPDATE students SET fee_status = 'paid'   WHERE tuition_overdue = 0");

        Schema::table('students', function (Blueprint $t) {
            $t->dropColumn(['tuition_overdue', 'tuition_note']);
        });
    }
};

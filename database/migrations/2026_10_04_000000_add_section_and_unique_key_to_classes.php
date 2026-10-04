<?php

use App\Models\SchoolClass;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One class per grade and section in a school.
 *
 * Nothing stopped "Grade 2A", "grade2a" and "Class 2A" being three classes, or a double-tapped Add
 * making two. `section` is stored on its own, and `normalized_key` (grade|SECTION, uppercased, no
 * spaces) carries a unique index with the school, so the database refuses a second copy however the
 * name was typed and however two requests race.
 *
 * Existing rows are keyed only where that does not collide. A school that already has duplicates
 * keeps them, unkeyed (NULL never collides), for the cleanup to merge — rather than this migration
 * failing on production data and taking the deploy with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            $table->string('section', 8)->default('')->after('grade_level');
            $table->string('normalized_key', 80)->nullable()->after('section');
        });

        $taken = [];
        DB::table('classes')->orderBy('created_at')->orderBy('id')->get()
            ->each(function ($row) use (&$taken) {
                $section = SchoolClass::sectionFromName((string) $row->name);
                $key = SchoolClass::keyFor($row->grade_level, $section);
                if ($key !== null && isset($taken[$row->school_id][$key])) {
                    $key = null;
                }
                if ($key !== null) {
                    $taken[$row->school_id][$key] = true;
                }
                DB::table('classes')->where('id', $row->id)
                    ->update(['section' => $section, 'normalized_key' => $key]);
            });

        Schema::table('classes', function (Blueprint $table) {
            $table->unique(['school_id', 'normalized_key'], 'classes_school_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            $table->dropUnique('classes_school_key_unique');
            $table->dropColumn(['section', 'normalized_key']);
        });
    }
};

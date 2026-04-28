<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add a UNIQUE index on (school_id, name, parent_phone) to close the
 * TOCTOU race in StudentsController::import: two principals importing
 * overlapping rosters at the same time could both pre-fetch, both find
 * no duplicate, and both insert. With this constraint MySQL refuses
 * the second insert; the import switches to insertOrIgnore + a
 * post-write reconciliation pass to mark losers as skipped.
 *
 * Pre-flight: refuse to add the constraint if existing rows already
 * violate it. Operators must resolve those manually rather than have
 * the migration silently delete data. In practice the prior code
 * never produced duplicates (SELECT-then-INSERT in single-request
 * traffic), so this should be a no-op check on real databases.
 */
return new class extends Migration {
    public function up(): void
    {
        $dups = DB::table('students')
            ->select('school_id', 'name', 'parent_phone', DB::raw('COUNT(*) AS c'))
            ->groupBy('school_id', 'name', 'parent_phone')
            ->having('c', '>', 1)
            ->get();

        if ($dups->isNotEmpty()) {
            $sample = $dups->take(5)->map(
                fn ($d) => "  - school={$d->school_id} name={$d->name} phone={$d->parent_phone} count={$d->c}"
            )->implode("\n");
            throw new \RuntimeException(
                "Cannot add unique constraint: {$dups->count()} duplicate (school, name, phone) groups exist.\n".
                "Sample:\n{$sample}\n".
                "Resolve manually (merge or delete) before running this migration."
            );
        }

        Schema::table('students', function (Blueprint $t) {
            $t->unique(
                ['school_id', 'name', 'parent_phone'],
                'students_school_name_phone_uniq'
            );
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $t) {
            $t->dropUnique('students_school_name_phone_uniq');
        });
    }
};

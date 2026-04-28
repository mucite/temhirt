<?php

namespace Tests\Unit;

use App\Models\Attendance;
use App\Models\Grade;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Exercises the auto-cleanup path in the
 * 2026_04_28_000000_add_unique_school_name_phone_to_students migration.
 *
 * The fresh-install path (no duplicates → just adds the index) is
 * already covered by every test that uses RefreshDatabase. This file
 * is the only place that proves the dedupe-pre-flight actually does
 * what it says: keeps the oldest row, repoints FK history, deletes
 * the duplicates, lets the unique index land afterwards.
 */
class StudentDuplicateCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleanup_keeps_oldest_repoints_history_drops_duplicates(): void
    {
        // Drop the unique index that RefreshDatabase already applied,
        // so we can synthesize a duplicate state and re-run the
        // migration's cleanup logic against it.
        Schema::table('students', function ($t) {
            $t->dropUnique('students_school_name_phone_uniq');
        });

        $school = School::create([
            'id' => 'school-x',
            'name' => 'Sch',
            'phone' => '0911000000',
            'license_number' => 'L',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);
        $class = SchoolClass::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => '1A',
            'grade_level' => '1',
            'section' => 'A',
            'created_at' => now(),
        ]);

        // Two students with identical (school, name, parent_phone). The
        // older one is the keeper; the newer one should be removed and
        // its history rolled forward onto the keeper.
        $oldId = (string) Str::uuid();
        $newId = (string) Str::uuid();
        TenantContext::runWithout(function () use ($school, $class, $oldId, $newId) {
            Student::create([
                'id' => $oldId,
                'school_id' => $school->id,
                'class_id' => $class->id,
                'name' => 'Abel Bekele',
                'parent_name' => 'Hiwot',
                'parent_phone' => '0911000111',
                'parent_language' => 'am',
                'is_active' => true,
                'created_at' => now()->subDays(2),
            ]);
            Student::create([
                'id' => $newId,
                'school_id' => $school->id,
                'class_id' => $class->id,
                'name' => 'Abel Bekele',
                'parent_name' => 'Hiwot',
                'parent_phone' => '0911000111',
                'parent_language' => 'am',
                'is_active' => true,
                'created_at' => now(),
            ]);
        });

        // Real history attached to the duplicate (newer) row — these
        // must end up on the keeper after cleanup, not deleted.
        Attendance::create([
            'id' => (string) Str::uuid(),
            'student_id' => $newId,
            'class_id' => $class->id,
            'date' => now()->toDateString(),
            'status' => 'absent',
            'marked_by' => null,
            'created_at' => now(),
        ]);
        Grade::create([
            'id' => (string) Str::uuid(),
            'student_id' => $newId,
            'class_id' => $class->id,
            'subject' => 'Math',
            'score' => 85,
            'max_score' => 100,
            'created_at' => now(),
        ]);
        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'recipient_name' => 'Hiwot',
            'recipient_phone' => '0911000111',
            'body' => 'test',
            'type' => 'absent',
            'status' => 'sent',
            'related_id' => $newId,
            'created_at' => now(),
        ]);

        // Re-run the migration. It should resolve the duplicate
        // in-place and re-add the unique index.
        $migration = require database_path('migrations/2026_04_28_000000_add_unique_school_name_phone_to_students.php');
        ob_start();   // swallow the [migration] echo so test output stays clean
        $migration->up();
        ob_end_clean();

        // Older row survives, newer one is gone.
        $this->assertNotNull(Student::find($oldId), 'oldest row must survive');
        $this->assertNull(Student::find($newId), 'newer duplicate must be removed');

        // History was repointed, not cascaded away.
        $this->assertSame(1, Attendance::where('student_id', $oldId)->count());
        $this->assertSame(1, Grade::where('student_id', $oldId)->count());
        $this->assertSame(1, SmsMessage::where('related_id', $oldId)->count());

        // Unique constraint is back in force — a fresh duplicate
        // attempt now throws.
        $this->expectException(QueryException::class);
        TenantContext::runWithout(fn () => Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'Abel Bekele',
            'parent_name' => 'Anyone',
            'parent_phone' => '0911000111',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]));
    }
}

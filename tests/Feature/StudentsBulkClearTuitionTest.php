<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TuitionPeriod;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Bulk-clear tuition_overdue. Replaces 30 separate per-student toggles
 * for a school that collects 30 weekly cash/Telebirr payments. Auth +
 * tenant isolation are the load-bearing assertions — a crafted
 * student_ids[] from another school must not flip rows the caller
 * shouldn't see.
 */
class StudentsBulkClearTuitionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Cache one class per school so multiple students in a test share it. */
    private array $classByShool = [];

    private function classFor(string $schoolId): SchoolClass
    {
        return $this->classByShool[$schoolId] ??= SchoolClass::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'name' => 'Test Class',
            'grade_level' => '4',
        ]);
    }

    private function overdueStudent(string $schoolId, string $name = 'Liya'): Student
    {
        $student = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'class_id' => $this->classFor($schoolId)->id,
            'name' => $name,
            'parent_name' => "Parent of $name",
            'parent_phone' => '0911000'.random_int(100, 999),
            'parent_language' => 'am',
            'tuition_overdue' => true,
            'tuition_note' => 'Term 1 + Term 2',
            'is_active' => true,
        ]);

        // Period rows accompany the boolean — the new model treats
        // periods as the source of truth, so a test student that's
        // tuition_overdue but has no period rows is malformed state.
        TuitionPeriod::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'student_id' => $student->id,
            'period_label' => 'Outstanding',
            'marked_at' => now(),
        ]);

        return $student;
    }

    public function test_principal_can_bulk_clear_overdue_students(): void
    {
        $ctx = $this->actingAsPrincipal();
        $a = $this->overdueStudent($ctx['school']->id, 'A');
        $b = $this->overdueStudent($ctx['school']->id, 'B');
        $c = $this->overdueStudent($ctx['school']->id, 'C');

        $this->post('/students/tuition/clear-bulk', [
            'student_ids' => [$a->id, $b->id, $c->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // All three flip to paid + notes cleared. tuition_note staying
        // populated after a clear would be misleading audit.
        foreach ([$a, $b, $c] as $row) {
            $fresh = Student::find($row->id);
            $this->assertFalse((bool) $fresh->tuition_overdue);
            $this->assertNull($fresh->tuition_note,
                'a paid student must not carry the unpaid-period note as residue');
        }
    }

    public function test_bulk_clear_refuses_students_from_another_school(): void
    {
        // Tenant isolation. A crafted POST with another school's
        // student id must NOT flip that row. The controller's school_id
        // WHERE clause is the gate; this test pins it down so a future
        // refactor can't quietly drop it.
        $ctx = $this->actingAsPrincipal();
        $mine = $this->overdueStudent($ctx['school']->id);

        // Build a second school + a student in it. We can't go through
        // the tenant-scoped factory because the test acts as principal
        // of school A; create directly.
        $foreignSchoolId = (string) Str::uuid();
        School::create([
            'id' => $foreignSchoolId,
            'name' => 'Other',
            'phone' => '0911000111',
            'license_number' => 'X',
            'region' => 'Addis',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
        ]);
        $foreign = $this->overdueStudent($foreignSchoolId, 'Foreign Student');

        $this->post('/students/tuition/clear-bulk', [
            'student_ids' => [$mine->id, $foreign->id],
        ])->assertRedirect();

        // Foreign-row read goes outside tenant scope; the BelongsToSchool
        // trait would otherwise filter it out and we'd misread "null"
        // as "the row got deleted" instead of "the row is in another
        // tenant we can't see."
        $this->assertFalse((bool) Student::find($mine->id)->tuition_overdue);
        $foreignFresh = TenantContext::runWithout(fn () => Student::find($foreign->id));
        $this->assertTrue((bool) $foreignFresh->tuition_overdue,
            'a foreign-school student id in the payload must NOT be cleared');
    }

    public function test_teacher_cannot_bulk_clear_tuition(): void
    {
        // Same auth shape as setTuition (single-row toggle). Teachers
        // don't drive payments — only principals.
        $teacherCtx = $this->actingAsTeacher();
        $row = $this->overdueStudent($teacherCtx['school']->id);

        $this->post('/students/tuition/clear-bulk', [
            'student_ids' => [$row->id],
        ])->assertForbidden();

        $this->assertTrue((bool) Student::find($row->id)->tuition_overdue,
            'a forbidden bulk-clear must NOT flip the row');
    }

    public function test_bulk_clear_with_no_overdue_rows_returns_noop_error(): void
    {
        // Caller submitted ids that are all already cleared (paid). Don't
        // pretend to "succeed" — return an explicit no-op so the
        // principal isn't misled into thinking 5 students were just
        // marked paid when in fact none were.
        $ctx = $this->actingAsPrincipal();
        $alreadyPaid = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $this->classFor($ctx['school']->id)->id,
            'name' => 'Already Paid',
            'parent_name' => 'P',
            'parent_phone' => '0911000200',
            'parent_language' => 'am',
            'tuition_overdue' => false, // already paid
            'is_active' => true,
        ]);

        $this->post('/students/tuition/clear-bulk', [
            'student_ids' => [$alreadyPaid->id],
        ])->assertRedirect()->assertSessionHas('error');
    }
}

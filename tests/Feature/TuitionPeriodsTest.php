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
 * Coverage for the period-aware tuition model. Replaces the binary
 * tuition_overdue flag with one row per period a student owes; the
 * boolean stays as a derived denormalized index. Tests cover all the
 * paths that maintain consistency between the table and the boolean.
 */
class TuitionPeriodsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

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

    private function student(string $schoolId, string $name = 'Liya'): Student
    {
        return Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'class_id' => $this->classFor($schoolId)->id,
            'name' => $name,
            'parent_name' => "Parent of $name",
            'parent_phone' => '0911000'.random_int(100, 999),
            'parent_language' => 'am',
            'tuition_overdue' => false,
            'is_active' => true,
        ]);
    }

    public function test_principal_can_add_a_specific_period_to_a_student(): void
    {
        $ctx = $this->actingAsPrincipal();
        $s = $this->student($ctx['school']->id);

        $this->post('/students/'.$s->id.'/tuition/period', [
            'period_label' => 'May 2026',
            'note' => 'Term 3 fees',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $period = TenantContext::runWithout(fn () => TuitionPeriod::where('student_id', $s->id)->first());
        $this->assertNotNull($period);
        $this->assertSame('May 2026', $period->period_label);
        $this->assertSame('Term 3 fees', $period->note);
        $this->assertNull($period->cleared_at);

        // The denormalized boolean follows the periods table.
        $this->assertTrue((bool) Student::find($s->id)->tuition_overdue,
            'adding a period must flip students.tuition_overdue to true');
    }

    public function test_clearing_one_period_keeps_the_student_overdue_when_others_remain(): void
    {
        // The headline behaviour change vs the old binary flag: a parent
        // who paid April but not May leaves the student overdue (May
        // still owed). The per-period clear preserves that nuance.
        $ctx = $this->actingAsPrincipal();
        $s = $this->student($ctx['school']->id);

        $april = TuitionPeriod::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'student_id' => $s->id,
            'period_label' => 'April 2026',
            'marked_at' => now()->subMonth(),
        ]);
        TuitionPeriod::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'student_id' => $s->id,
            'period_label' => 'May 2026',
            'marked_at' => now(),
        ]);
        Student::find($s->id)->update(['tuition_overdue' => true]);

        $this->post('/students/tuition/period/'.$april->id.'/clear')
            ->assertRedirect()->assertSessionHasNoErrors();

        $april->refresh();
        $this->assertNotNull($april->cleared_at);
        $this->assertTrue((bool) Student::find($s->id)->tuition_overdue,
            'clearing April with May still owed must keep tuition_overdue=true');
    }

    public function test_clearing_the_last_period_flips_student_to_paid(): void
    {
        $ctx = $this->actingAsPrincipal();
        $s = $this->student($ctx['school']->id);

        $period = TuitionPeriod::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'student_id' => $s->id,
            'period_label' => 'April 2026',
            'marked_at' => now(),
        ]);
        Student::find($s->id)->update(['tuition_overdue' => true]);

        $this->post('/students/tuition/period/'.$period->id.'/clear')->assertRedirect();

        $this->assertFalse((bool) Student::find($s->id)->tuition_overdue,
            'when the last unpaid period closes, the student flips back to paid');
    }

    public function test_bulk_add_period_inserts_one_row_per_student(): void
    {
        $ctx = $this->actingAsPrincipal();
        $a = $this->student($ctx['school']->id, 'A');
        $b = $this->student($ctx['school']->id, 'B');
        $c = $this->student($ctx['school']->id, 'C');

        $this->post('/students/tuition/period/bulk', [
            'student_ids' => [$a->id, $b->id, $c->id],
            'period_label' => 'May 2026',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(3, TenantContext::runWithout(fn () => TuitionPeriod::where('period_label', 'May 2026')->count()));
        // All three flip to overdue.
        foreach ([$a, $b, $c] as $row) {
            $this->assertTrue((bool) Student::find($row->id)->tuition_overdue);
        }
    }

    public function test_bulk_add_period_refuses_students_from_another_school(): void
    {
        // Cross-tenant safety. A crafted POST mixing a foreign-school
        // student id with one of the caller's must NOT insert a row
        // for the foreign student. Same gate as bulk-clear.
        $ctx = $this->actingAsPrincipal();
        $mine = $this->student($ctx['school']->id);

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
        $foreign = $this->student($foreignSchoolId, 'Foreign');

        $this->post('/students/tuition/period/bulk', [
            'student_ids' => [$mine->id, $foreign->id],
            'period_label' => 'May 2026',
        ])->assertRedirect();

        $this->assertSame(1, TenantContext::runWithout(fn () => TuitionPeriod::where('period_label', 'May 2026')->count()),
            'only the caller-school student must get a period row');
        $this->assertSame(0, TenantContext::runWithout(fn () => TuitionPeriod::where('student_id', $foreign->id)->count()));
    }

    public function test_teacher_cannot_add_or_clear_periods(): void
    {
        // Teachers don't drive payments — same auth shape as the
        // existing setTuition + bulk-clear endpoints.
        $teacherCtx = $this->actingAsTeacher();
        $s = $this->student($teacherCtx['school']->id);

        $this->post('/students/'.$s->id.'/tuition/period', [
            'period_label' => 'May 2026',
        ])->assertForbidden();

        $period = TuitionPeriod::create([
            'id' => (string) Str::uuid(),
            'school_id' => $teacherCtx['school']->id,
            'student_id' => $s->id,
            'period_label' => 'April 2026',
            'marked_at' => now(),
        ]);
        $this->post('/students/tuition/period/'.$period->id.'/clear')->assertForbidden();
    }

    public function test_clearing_an_already_cleared_period_returns_error(): void
    {
        $ctx = $this->actingAsPrincipal();
        $s = $this->student($ctx['school']->id);

        $period = TuitionPeriod::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'student_id' => $s->id,
            'period_label' => 'April 2026',
            'marked_at' => now()->subDay(),
            'cleared_at' => now(),
        ]);

        $this->post('/students/tuition/period/'.$period->id.'/clear')
            ->assertRedirect()->assertSessionHas('error');
    }
}

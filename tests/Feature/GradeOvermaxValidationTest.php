<?php

namespace Tests\Feature;

use App\Models\Grade;
use App\Models\SchoolClass;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pre-validation, GradesController accepted Mathematics 150/100,
 * stored it, sent the parent "የAbel Haile የሒሳብ ውጤት 150/100 ነው",
 * and rendered "150%" in green. The fix clamps server-side via an
 * explicit cross-field check; this file pins that clamp down so a
 * future refactor can't quietly weaken it.
 */
class GradeOvermaxValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function classWithStudent(string $schoolId): array
    {
        // The fixture's Grade 4A when it made one: a school has one class per grade and section.
        $class = SchoolClass::where('school_id', $schoolId)->where('normalized_key', '4|A')->first()
            ?? SchoolClass::create([
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'name' => 'Grade 4A',
                'grade_level' => '4',
            ]);
        $student = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'class_id' => $class->id,
            'name' => 'Abel Haile',
            'parent_name' => 'Haile Gebre',
            'parent_phone' => '0911000222',
            'parent_language' => 'am',
            'is_active' => true,
        ]);

        return [$class, $student];
    }

    public function test_score_higher_than_out_of_is_refused(): void
    {
        Carbon::setTestNow('2026-04-15 14:30:00');
        $ctx = $this->actingAsPrincipal();
        [$class, $student] = $this->classWithStudent($ctx['school']->id);

        $response = $this->post('/grades', [
            'student_id' => $student->id,
            'class_id' => $class->id,
            'term' => 'Term 1',
            'grades' => json_encode([
                ['subject' => 'Mathematics', 'score' => 150, 'max_score' => 100],
            ]),
        ]);

        $response->assertSessionHasErrors('grades.0.score');

        // No row written, no SMS sent — the validator must short-circuit
        // before either side effect.
        $this->assertSame(0, TenantContext::runWithout(fn () => Grade::count()));
        $this->assertSame(0, SmsMessage::count());
    }

    public function test_score_equal_to_out_of_is_allowed(): void
    {
        // Boundary — perfect score must work.
        Carbon::setTestNow('2026-04-15 14:30:00');
        $ctx = $this->actingAsPrincipal();
        [$class, $student] = $this->classWithStudent($ctx['school']->id);

        $this->post('/grades', [
            'student_id' => $student->id,
            'class_id' => $class->id,
            'term' => 'Term 1',
            'grades' => json_encode([
                ['subject' => 'Mathematics', 'score' => 100, 'max_score' => 100],
            ]),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, TenantContext::runWithout(fn () => Grade::where('student_id', $student->id)->count()));
    }

    public function test_double_submit_records_the_grade_and_texts_the_parent_once(): void
    {
        // A double tap on slow 3G sends the same sheet twice. Stored twice
        // it skews the class average; texted twice it bills the school.
        Carbon::setTestNow('2026-04-15 14:30:00');
        $ctx = $this->actingAsPrincipal();
        [$class, $student] = $this->classWithStudent($ctx['school']->id);
        $submit = fn () => $this->post('/grades', [
            'student_id' => $student->id,
            'class_id' => $class->id,
            'term' => 'Term 1',
            'grades' => json_encode([
                ['subject' => 'Mathematics', 'score' => 80, 'max_score' => 100],
            ]),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $submit();
        $submit();

        $this->assertSame(1, TenantContext::runWithout(fn () => Grade::where('student_id', $student->id)->count()));
        $this->assertSame(1, SmsMessage::count());

        // A different score a minute later is a real correction and saves.
        Carbon::setTestNow('2026-04-15 14:31:30');
        $this->post('/grades', [
            'student_id' => $student->id,
            'class_id' => $class->id,
            'term' => 'Term 1',
            'grades' => json_encode([
                ['subject' => 'Mathematics', 'score' => 85, 'max_score' => 100],
            ]),
        ])->assertRedirect();
        $this->assertSame(2, TenantContext::runWithout(fn () => Grade::where('student_id', $student->id)->count()));
    }

    public function test_one_overmax_row_in_a_batch_blocks_the_entire_save(): void
    {
        // A teacher batch-grading 5 subjects who fat-fingers one row
        // shouldn't get 4 partial saves. Validator runs before the
        // DB::transaction in the controller, so an early throw aborts
        // every row in the batch — verified by row count.
        Carbon::setTestNow('2026-04-15 14:30:00');
        $ctx = $this->actingAsPrincipal();
        [$class, $student] = $this->classWithStudent($ctx['school']->id);

        $response = $this->post('/grades', [
            'student_id' => $student->id,
            'class_id' => $class->id,
            'term' => 'Term 1',
            'grades' => json_encode([
                ['subject' => 'Mathematics', 'score' => 80, 'max_score' => 100],
                ['subject' => 'Science', 'score' => 110, 'max_score' => 100], // bad
                ['subject' => 'English', 'score' => 75, 'max_score' => 100],
            ]),
        ]);

        $response->assertSessionHasErrors('grades.1.score');
        $this->assertSame(0, TenantContext::runWithout(fn () => Grade::count()),
            'no partial saves — the entire batch must abort when any row is invalid');
    }
}

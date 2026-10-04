<?php

namespace Tests\Feature;

use App\Models\SchoolClass;
use App\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * One class per grade and section, named from what was picked.
 *
 * A school without a saved structure used to get two free-text boxes, so it stored "Grade 4a" with
 * grade 12, classes with no grade, and "Grade 2A" beside "grade2a". The form is always the guided
 * one now, the name is built on the server, and a class that already exists is refused.
 */
class ClassFormTest extends TestCase
{
    use RefreshDatabase;

    private function classes(string $schoolId)
    {
        return TenantContext::runWithout(fn () => SchoolClass::where('school_id', $schoolId)->orderBy('name')->get());
    }

    public function test_the_name_is_built_from_grade_and_section(): void
    {
        $ctx = $this->actingAsPrincipal(['createClass' => false]);

        $this->from('/settings/classes')
            ->post('/settings/classes', ['grade_level' => '7', 'section' => 'b', 'name' => 'ignored'])
            ->assertRedirect('/settings/classes')
            ->assertSessionHas('toast');

        $class = $this->classes($ctx['school']->id)->sole();
        $this->assertSame('Grade 7B', $class->name);
        $this->assertSame('7', $class->grade_level);
        $this->assertSame('B', $class->section);
    }

    public function test_a_grade_is_required(): void
    {
        $ctx = $this->actingAsPrincipal(['createClass' => false]);

        $this->from('/settings/classes')
            ->post('/settings/classes', ['section' => 'A'])
            ->assertSessionHasErrors('grade_level');

        $this->assertCount(0, $this->classes($ctx['school']->id));
    }

    public function test_without_its_own_grade_list_a_school_picks_from_one_to_twelve(): void
    {
        $ctx = $this->actingAsPrincipal(['createClass' => false]);

        $this->from('/settings/classes')->post('/settings/classes', ['grade_level' => '13', 'section' => 'A'])
            ->assertSessionHasErrors('grade_level');
        $this->from('/settings/classes')->post('/settings/classes', ['grade_level' => '12', 'section' => 'A'])
            ->assertSessionHas('toast');

        $this->assertSame(['Grade 12A'], $this->classes($ctx['school']->id)->pluck('name')->all());
    }

    public function test_a_grade_outside_the_schools_own_list_is_refused(): void
    {
        $ctx = $this->actingAsPrincipal([
            'createClass' => false,
            'school' => ['grade_levels' => ['KG', '1', '2'], 'sections' => ['A', 'B']],
        ]);

        $this->from('/settings/classes')->post('/settings/classes', ['grade_level' => '4', 'section' => 'A'])
            ->assertSessionHasErrors('grade_level');
        $this->from('/settings/classes')->post('/settings/classes', ['grade_level' => 'KG', 'section' => 'A'])
            ->assertSessionHas('toast');

        $this->assertSame(['Grade KG A'], $this->classes($ctx['school']->id)->pluck('name')->all());
    }

    public function test_the_same_class_typed_differently_is_refused(): void
    {
        $ctx = $this->actingAsPrincipal(); // the fixture already has Grade 4 / A

        $this->from('/settings/classes')
            ->post('/settings/classes', ['grade_level' => '4', 'section' => ' a '])
            ->assertRedirect('/settings/classes')
            ->assertSessionHas('error', __('set.classes.duplicate', ['name' => 'Grade 4A']));

        $this->assertCount(1, $this->classes($ctx['school']->id));
    }

    public function test_a_grade_taught_as_one_class_needs_no_section_and_is_kept_unique(): void
    {
        $ctx = $this->actingAsPrincipal(['createClass' => false]);

        $this->from('/settings/classes')->post('/settings/classes', ['grade_level' => '5', 'section' => ''])
            ->assertSessionHas('toast');
        $this->from('/settings/classes')->post('/settings/classes', ['grade_level' => '5'])
            ->assertSessionHas('error');

        $this->assertSame(['Grade 5'], $this->classes($ctx['school']->id)->pluck('name')->all());
    }

    public function test_the_database_refuses_a_duplicate_that_skips_the_form(): void
    {
        $ctx = $this->actingAsPrincipal();

        $this->expectException(UniqueConstraintViolationException::class);
        SchoolClass::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'name' => 'grade 4 a',
            'grade_level' => '4',
        ]);
    }

    public function test_a_class_can_be_renamed_but_not_onto_another(): void
    {
        $ctx = $this->actingAsPrincipal();
        $this->from('/settings/classes')->post('/settings/classes', ['grade_level' => '4', 'section' => 'B']);

        $this->from('/settings/classes')
            ->patch('/settings/classes/'.$ctx['class']->id, ['grade_level' => '4', 'section' => 'B'])
            ->assertSessionHas('error', __('set.classes.duplicate', ['name' => 'Grade 4B']));

        $this->from('/settings/classes')
            ->patch('/settings/classes/'.$ctx['class']->id, ['grade_level' => '6', 'section' => 'C'])
            ->assertSessionHas('toast');

        $this->assertSame(['Grade 4B', 'Grade 6C'], $this->classes($ctx['school']->id)->pluck('name')->all());
    }

    public function test_every_school_gets_the_guided_form(): void
    {
        $this->actingAsPrincipal();

        $this->get('/settings/classes')
            ->assertOk()
            ->assertSee(__('set.classes.chooseGrade'))
            ->assertSee(__('set.classes.defaultGrades'))
            ->assertDontSee('placeholder="Grade 4A"', false);
    }

    public function test_sections_and_keys_are_read_the_same_way_however_the_name_was_typed(): void
    {
        $this->assertSame('A', SchoolClass::sectionFromName('Grade 4a'));
        $this->assertSame('S', SchoolClass::sectionFromName('Grade2s'));
        $this->assertSame('', SchoolClass::sectionFromName('Grade 5'));
        $this->assertSame('4|A', SchoolClass::keyFor('4', 'a'));
        $this->assertSame('KG|', SchoolClass::keyFor(' kg ', ''));
        $this->assertNull(SchoolClass::keyFor(null, 'A'));
    }
}

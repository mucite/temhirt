<?php

namespace Tests\Feature;

use App\Models\SchoolClass;
use App\Models\Student;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * students, attendance and grades cascade from classes. Deleting a class
 * whose children were all moved up would silently erase their history.
 */
class ClassDeleteHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_class_with_attendance_history_is_kept_and_the_reason_is_shown(): void
    {
        $ctx = $this->actingAsPrincipal();
        $old = $ctx['class'];
        $new = SchoolClass::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'name' => 'Grade 5A',
            'grade_level' => '5',
        ]);
        // A child moved up to 5A, with last year's attendance still under 4A.
        $student = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $new->id,
            'name' => 'Abel Haile',
            'parent_name' => 'Haile',
            'parent_phone' => '0911000222',
            'parent_language' => 'am',
            'is_active' => true,
        ]);
        DB::table('attendance')->insert([
            'id' => (string) Str::uuid(),
            'student_id' => $student->id,
            'class_id' => $old->id,
            'date' => '2026-03-02',
            'status' => 'absent',
            'created_at' => now(),
        ]);

        $this->from('/settings/classes')
            ->delete('/settings/classes/'.$old->id)
            ->assertRedirect('/settings/classes')
            ->assertSessionHas('error', __('set.classes.hasHistory'));

        $this->assertNotNull(TenantContext::runWithout(fn () => SchoolClass::find($old->id)));
        $this->assertSame(1, DB::table('attendance')->count());

        // The error now reaches the screen through the app layout.
        $this->get('/settings/classes')->assertSee(__('set.classes.hasHistory'));
    }

    public function test_a_class_that_was_never_used_can_be_deleted(): void
    {
        $ctx = $this->actingAsPrincipal();
        $empty = SchoolClass::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'name' => 'Grade 6B',
            'grade_level' => '6',
        ]);

        $this->delete('/settings/classes/'.$empty->id)->assertSessionHas('toast');

        $this->assertNull(TenantContext::runWithout(fn () => SchoolClass::find($empty->id)));
    }
}

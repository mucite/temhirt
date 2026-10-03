<?php

namespace Tests\Feature;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * (school, name, parent_phone) is unique. Editing a student into another
 * student's pair used to hit the unique index and show a 500.
 */
class StudentUpdateDuplicateTest extends TestCase
{
    use RefreshDatabase;

    public function test_editing_into_an_existing_name_and_phone_shows_the_duplicate_message(): void
    {
        $ctx = $this->actingAsPrincipal();
        $make = fn (string $name, bool $active) => Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => $name,
            'parent_name' => 'Bekele',
            'parent_phone' => '0911000222',
            'parent_language' => 'am',
            'is_active' => $active,
        ]);
        $make('Abel Bekele', false); // archived
        $typo = $make('Abel Bekel', true);

        $this->from('/students/'.$typo->id)
            ->patch('/students/'.$typo->id, ['name' => 'Abel Bekele'])
            ->assertRedirect('/students/'.$typo->id)
            ->assertSessionHas('error', __('stu.toast.duplicate', ['name' => 'Abel Bekele']));

        $this->assertSame('Abel Bekel', $typo->fresh()->name);
    }
}

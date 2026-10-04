<?php

namespace Tests\Feature;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A failed SMS on a student's page reads as words, not as a translation key.
 *
 * The gateway stores the reason as a key (sms.error.refused) and every other screen runs it through
 * __(); the student page printed it as it was, so a principal saw "sms.error.refused".
 */
class StudentSmsErrorTranslationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_message_shows_its_reason_translated(): void
    {
        $ctx = $this->actingAsPrincipal();
        $student = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Abel Haile',
            'parent_name' => 'Haile',
            'parent_phone' => '0911000444',
            'parent_language' => 'am',
            'is_active' => true,
        ]);
        DB::table('sms_messages')->insert([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'recipient_name' => 'Haile',
            'recipient_phone' => '0911000444',
            'body' => 'Test message',
            'segments' => 1,
            'type' => 'custom',
            'status' => 'failed',
            'error_message' => 'sms.error.refused',
            'related_id' => $student->id,
            'created_at' => now(),
        ]);

        $this->get('/students/'.$student->id)
            ->assertOk()
            ->assertSee(__('sms.error.refused'))
            ->assertDontSee('sms.error.refused');
    }
}

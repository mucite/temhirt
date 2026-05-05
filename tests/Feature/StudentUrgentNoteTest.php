<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Sms\Templates;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the per-student urgent SMS path that bypasses the
 * 06:00–21:00 quiet window via the urgent_student_note template.
 *
 * Guardrails verified:
 *   1. Template id is on the QUIET_HOURS_BYPASS_TEMPLATES allowlist.
 *   2. Template renders with a localized "URGENT —" prefix.
 *   3. Auth mirrors sendNote — principal anywhere, teacher only for
 *      students in their assigned classes.
 *   4. After-hours send is NOT deferred (status='scheduled') — bypass
 *      routes straight to the gateway.
 *   5. Per-school rate limit refuses a second urgent inside the cooldown
 *      window, and stamps schools.last_urgent_sms_at on success.
 */
class StudentUrgentNoteTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function studentInClass(string $schoolId, string $classId): Student
    {
        return Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'class_id' => $classId,
            'name' => 'Liya',
            'parent_name' => 'Tadesse',
            'parent_phone' => '0911222333',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]);
    }

    public function test_urgent_template_is_on_the_quiet_hours_bypass_list(): void
    {
        // Single source of truth for the bypass: if this constant ever
        // drifts off urgent_student_note, the after-hours path silently
        // defers to 06:00 and the feature dies — every other test below
        // would still appear to "work" but for the wrong reason.
        $this->assertTrue(Templates::bypassesQuietHours('urgent_student_note'));
        $this->assertContains('urgent_student_note', Templates::all());
    }

    public function test_template_renders_with_localized_urgent_prefix(): void
    {
        $am = Templates::render('urgent_student_note', [
            'childName' => 'ሊያ',
            'message' => 'ትኩሳት አለባት፣ እባክዎ ይውሰዷት',
            'senderName' => 'ሕይወት',
            'senderRole' => 'principal',
            'schoolName' => 'Test School',
        ], 'am');
        $en = Templates::render('urgent_student_note', [
            'childName' => 'Liya',
            'message' => 'Has a fever, please collect her',
            'senderName' => 'Hiwot',
            'senderRole' => 'teacher',
            'schoolName' => 'Test School',
        ], 'en');

        $this->assertStringStartsWith('አስቸኳይ', $am);
        $this->assertStringContainsString('ሊያ', $am);
        $this->assertStringStartsWith('URGENT', $en);
        $this->assertStringContainsString('Liya', $en);
        $this->assertStringContainsString('Hiwot', $en);
    }

    public function test_after_hours_urgent_send_is_not_deferred(): void
    {
        // 19:00 UTC = 22:00 Addis — a regular note here would defer to
        // next 06:00. The urgent path must skip the deferral block.
        Carbon::setTestNow('2026-04-15 19:00:00');

        $ctx = $this->actingAsPrincipal();
        $student = $this->studentInClass($ctx['school']->id, $ctx['class']->id);

        $this->post('/students/'.$student->id.'/urgent-note', [
            'message' => 'Pick up your child now — power outage.',
        ])->assertRedirect();

        $rows = TenantContext::runWithout(fn () => SmsMessage::where('related_id', $student->id)->get());
        $this->assertCount(1, $rows, 'one SmsMessage row must be logged for the urgent send');
        $this->assertNotSame('scheduled', $rows[0]->status,
            'urgent_student_note must bypass quiet hours — row should not be scheduled to next 06:00');
        $this->assertSame('custom', $rows[0]->type,
            'urgent rows ride type=custom so they also bypass the per-recipient daily cap');
    }

    public function test_principal_can_send_urgent_anywhere_in_school(): void
    {
        $ctx = $this->actingAsPrincipal();
        $student = $this->studentInClass($ctx['school']->id, $ctx['class']->id);

        $this->post('/students/'.$student->id.'/urgent-note', [
            'message' => 'Pickup now',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Rate-limit anchor stamped on success.
        $school = School::find($ctx['school']->id);
        $this->assertNotNull($school->last_urgent_sms_at,
            'a successful urgent send must stamp schools.last_urgent_sms_at');
    }

    public function test_teacher_can_send_urgent_for_assigned_student(): void
    {
        $ctx = $this->actingAsTeacher();
        $student = $this->studentInClass($ctx['school']->id, $ctx['class']->id);

        $this->post('/students/'.$student->id.'/urgent-note', [
            'message' => 'Liya has a fever, please collect her',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_teacher_cannot_send_urgent_for_unassigned_student(): void
    {
        $ctx = $this->actingAsTeacher();

        // Different class in the same school — teacher is not assigned.
        $otherClass = SchoolClass::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'name' => '5B',
            'grade_level' => '5',
            'section' => 'B',
            'created_at' => now(),
        ]);
        $student = $this->studentInClass($ctx['school']->id, $otherClass->id);

        $this->post('/students/'.$student->id.'/urgent-note', [
            'message' => 'Pickup now',
        ])->assertForbidden();
    }

    public function test_rate_limit_blocks_second_urgent_inside_cooldown(): void
    {
        // Default cooldown is 10 minutes. Stamp last_urgent_sms_at to
        // 4 minutes ago — well inside the window.
        $ctx = $this->actingAsPrincipal();
        $ctx['school']->forceFill(['last_urgent_sms_at' => now()->subMinutes(4)])->save();

        $student = $this->studentInClass($ctx['school']->id, $ctx['class']->id);

        $this->post('/students/'.$student->id.'/urgent-note', [
            'message' => 'Second urgent inside the cooldown',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame(0,
            TenantContext::runWithout(fn () => SmsMessage::where('related_id', $student->id)->count()),
            'rate-limited urgent must not write an SmsMessage row — refusal happens before SmsService::send');
    }

    public function test_rate_limit_allows_send_after_cooldown_elapses(): void
    {
        $ctx = $this->actingAsPrincipal();
        // 11 minutes ago — past the 10-minute default interval.
        $ctx['school']->forceFill(['last_urgent_sms_at' => now()->subMinutes(11)])->save();

        $student = $this->studentInClass($ctx['school']->id, $ctx['class']->id);

        $this->post('/students/'.$student->id.'/urgent-note', [
            'message' => 'Cooldown elapsed, send through',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }
}

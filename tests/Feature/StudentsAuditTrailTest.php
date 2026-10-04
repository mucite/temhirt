<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsMessage;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Audit-trail integrity for the student profile.
 *
 * Two correctness rules a UAT pass surfaced:
 *   1. Siblings sharing parent_phone must NOT see each other's targeted
 *      SMS (notes / grades / tuition reminders) on their respective
 *      audit trails — the principal would otherwise read sibling A's
 *      grade SMS while reviewing sibling B's record.
 *   2. Editing a student's parent_phone must trigger a welcome SMS to
 *      the new line so the parent learns school messages now arrive
 *      there. Mirrors the store() flow.
 */
class StudentsAuditTrailTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The school's Grade 4A — the fixture's if it made one, since a school has one class per grade and section. */
    private function classFor(School $school): SchoolClass
    {
        return SchoolClass::where('school_id', $school->id)->where('normalized_key', '4|A')->first()
            ?? SchoolClass::create([
                'id' => (string) Str::uuid(),
                'school_id' => $school->id,
                'name' => '4A',
                'grade_level' => '4',
            ]);
    }

    private function student(School $school, SchoolClass $class, string $name, string $phone): Student
    {
        return Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => $name,
            'parent_name' => "Parent of $name",
            'parent_phone' => $phone,
            'parent_language' => 'am',
            'is_active' => true,
        ]);
    }

    public function test_sibling_audit_trail_does_not_leak_targeted_sms_across_students(): void
    {
        // Wednesday mid-morning so any background gates are predictable.
        Carbon::setTestNow('2026-04-15 06:00:00');
        $ctx = $this->actingAsPrincipal();
        $class = $this->classFor($ctx['school']);

        $sharedPhone = '0911234567';
        $abel = $this->student($ctx['school'], $class, 'Abel', $sharedPhone);
        $sara = $this->student($ctx['school'], $class, 'Sara', $sharedPhone);

        // SMS targeted at Abel (note from a teacher) — has related_id=abel.
        // The bug: this row was leaking onto Sara's profile because they
        // share parent_phone.
        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'recipient_name' => 'Parent of Abel',
            'recipient_phone' => $sharedPhone,
            'body' => 'About Abel — note',
            'type' => 'note',
            'related_id' => $abel->id,
            'sent_by' => $ctx['user']->id,
            'status' => 'sent',
            'created_at' => now(),
        ]);

        // Untargeted SMS (welcome / generic) with NULL related_id —
        // should appear on BOTH siblings' profiles since there's no
        // entity to anchor it to. Tests that the whereNull branch still
        // works as a safety net for legacy / orphan rows.
        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'recipient_name' => 'Parent',
            'recipient_phone' => $sharedPhone,
            'body' => 'Welcome to the school',
            'type' => 'welcome',
            'related_id' => null,
            'sent_by' => $ctx['user']->id,
            'status' => 'sent',
            'created_at' => now(),
        ]);

        // Sara's profile must NOT include Abel's note even though phones match.
        // Sibling-leak: targeted "About Abel" note must NOT appear on
        // Sara's audit; untargeted welcome (NULL related_id) MUST still
        // surface on both siblings as a safety net for legacy/orphan rows.
        $resp = $this->get("/students/{$sara->id}");
        $resp->assertOk();
        $resp->assertDontSee('About Abel — note');
        $resp->assertSee('Welcome to the school');

        // Abel's profile DOES see his own note + the orphan welcome.
        $resp = $this->get("/students/{$abel->id}");
        $resp->assertOk();
        $resp->assertSee('About Abel — note');
        $resp->assertSee('Welcome to the school');
    }

    public function test_editing_parent_phone_sends_welcome_sms_to_new_number(): void
    {
        // Wednesday mid-morning, in-window so the welcome fires now (not
        // deferred). Welcome bypasses evening-push hold.
        Carbon::setTestNow('2026-04-15 06:00:00');
        $ctx = $this->actingAsPrincipal();
        $class = $this->classFor($ctx['school']);
        $student = $this->student($ctx['school'], $class, 'Liya', '0911000444');

        // Edit just the phone.
        $this->patch("/students/{$student->id}", [
            'name' => $student->name,
            'parent_name' => $student->parent_name,
            'parent_phone' => '0911000555',
            'parent_language' => 'am',
            'class_id' => $class->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // A welcome SMS row was queued/sent against the new phone.
        $welcome = SmsMessage::where('school_id', $ctx['school']->id)
            ->where('type', 'welcome')
            ->where('related_id', $student->id)
            ->first();

        $this->assertNotNull($welcome,
            'phone change must trigger a welcome SMS so the parent on the new line knows the school will reach them here');
        $this->assertSame('0911000555', $welcome->recipient_phone,
            'welcome must go to the NEW number, not the old one');
    }

    public function test_editing_other_fields_without_phone_change_does_not_trigger_welcome(): void
    {
        // Renaming a student or moving them to another class must not
        // burn a welcome SMS — that would spam the parent every time
        // a typo is fixed.
        Carbon::setTestNow('2026-04-15 06:00:00');
        $ctx = $this->actingAsPrincipal();
        $class = $this->classFor($ctx['school']);
        $student = $this->student($ctx['school'], $class, 'Liya', '0911000444');

        $this->patch("/students/{$student->id}", [
            'name' => 'Liya Tadesse',  // rename only
            'parent_name' => $student->parent_name,
            'parent_phone' => $student->parent_phone,  // unchanged
            'parent_language' => 'am',
            'class_id' => $class->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, SmsMessage::where('school_id', $ctx['school']->id)
            ->where('type', 'welcome')
            ->count(),
            'rename without phone change must not send a welcome');
    }
}

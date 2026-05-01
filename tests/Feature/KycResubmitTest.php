<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SmsMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the principal-driven KYC resubmit path
 * (POST /settings/school/resubmit-kyc) and the SMS-log queue-visibility
 * fix that goes with it. Both surfaces ship together because they're
 * the answer to the same support question: "I was rejected — where do
 * I fix it?" / "the dashboard says 1 queued, why doesn't the log
 * show it?".
 */
class KycResubmitTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejected_principal_sees_kyc_card_on_settings_school(): void
    {
        $ctx = $this->actingAsPrincipal([
            'school' => [
                'kyc_status' => 'rejected',
                'kyc_notes' => '[2026-04-30 10:00] rejected by Admin: licence number was unreadable',
            ],
        ]);

        // Assert on the stable form action — the visible copy localizes to
        // Amharic by default in the test harness, but the route URL never
        // changes locale.
        $this->get('/settings/school')
            ->assertOk()
            ->assertSee('action="'.route('settings.school.resubmitKyc').'"', false);
    }

    public function test_rejection_banner_extracts_real_reason_not_timestamp_fragment(): void
    {
        // The kyc_notes line uses [HH:MM] which contains a colon. The old
        // greedy regex matched at the *first* colon (inside the timestamp)
        // and the displayed "reason" was "07] rejected by Name: real
        // reason". Lock the fix: the visible reason must be exactly the
        // text after the "rejected by Name:" segment.
        $this->actingAsPrincipal([
            'school' => [
                'kyc_status' => 'rejected',
                'kyc_notes' => '[2026-04-30 10:07] rejected by Musie Kebede: Not verified',
            ],
        ]);

        $resp = $this->get('/settings/billing')->assertOk();
        $resp->assertSee('Not verified', false);
        $resp->assertDontSee('07] rejected by', false);
    }

    public function test_verified_principal_does_not_see_kyc_card(): void
    {
        $this->actingAsPrincipal(['school' => ['kyc_status' => 'verified']]);

        $this->get('/settings/school')
            ->assertOk()
            ->assertDontSee('action="'.route('settings.school.resubmitKyc').'"', false);
    }

    public function test_resubmit_updates_school_flips_status_and_appends_audit_line(): void
    {
        $ctx = $this->actingAsPrincipal([
            'school' => [
                'kyc_status' => 'rejected',
                'kyc_notes' => '[2026-04-30 10:00] rejected by Admin: licence number was unreadable',
                'license_number' => 'BAD-OLD',
                'region' => 'Addis Ababa',
                'city' => 'Addis',
                'name' => 'Old Name',
            ],
        ]);

        $this->post('/settings/school/resubmit-kyc', [
            'name' => 'Bole Primary School',
            'license_number' => 'AAEB-PRI-2024-1234',
            'region' => 'Oromia',
            'city' => 'Bishoftu',
            'note' => 'License number was a typo; office moved to Bishoftu.',
        ])->assertRedirect(route('settings.school'))->assertSessionHasNoErrors();

        $fresh = School::find($ctx['school']->id);
        $this->assertSame('Bole Primary School', $fresh->name);
        $this->assertSame('AAEB-PRI-2024-1234', $fresh->license_number);
        $this->assertSame('Oromia', $fresh->region);
        $this->assertSame('Bishoftu', $fresh->city);
        $this->assertSame('pending', $fresh->kyc_status,
            'resubmit must put the school back into the review queue');
        $this->assertNull($fresh->kyc_verified_at);
        $this->assertNull($fresh->kyc_verified_by);

        // Audit trail is append-only — the original rejection line stays.
        $this->assertStringContainsString('rejected by Admin: licence number was unreadable', $fresh->kyc_notes);
        $this->assertStringContainsString('resubmitted by Test Principal', $fresh->kyc_notes);
        $this->assertStringContainsString('License number was a typo', $fresh->kyc_notes);
    }

    public function test_resubmit_requires_all_kyc_fields(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['kyc_status' => 'rejected']]);

        $this->post('/settings/school/resubmit-kyc', [])
            ->assertRedirect()
            ->assertSessionHasErrors(['name', 'license_number', 'region', 'city']);

        $this->assertSame('rejected', School::find($ctx['school']->id)->kyc_status);
    }

    public function test_resubmit_rejects_invalid_region(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['kyc_status' => 'rejected']]);

        $this->post('/settings/school/resubmit-kyc', [
            'name' => 'A School',
            'license_number' => 'L-1',
            'region' => 'Nowhere',
            'city' => 'Addis',
        ])->assertRedirect()->assertSessionHasErrors('region');

        $this->assertSame('rejected', School::find($ctx['school']->id)->kyc_status);
    }

    public function test_resubmit_refused_when_school_is_not_rejected(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['kyc_status' => 'pending']]);

        // Valid sub-city ('Bole') so validation passes and we exercise
        // the state-gate, not the city rule. Pre-Form-Request the
        // controller used to short-circuit before validation; now
        // validation runs first via ResubmitKycRequest, so the payload
        // has to be otherwise valid for the gate to be reached.
        $this->post('/settings/school/resubmit-kyc', [
            'name' => 'A School',
            'license_number' => 'L-1',
            'region' => 'Addis Ababa',
            'city' => 'Bole',
        ])->assertRedirect()->assertSessionHas('error');

        // Status stays pending — no flip, no spurious "resubmitted" audit line.
        $fresh = School::find($ctx['school']->id);
        $this->assertSame('pending', $fresh->kyc_status);
        $this->assertEmpty($fresh->kyc_notes);
    }

    public function test_teacher_cannot_resubmit_kyc(): void
    {
        $this->actingAsTeacher(['school' => ['kyc_status' => 'rejected']]);

        $this->post('/settings/school/resubmit-kyc', [
            'name' => 'Hijack School',
            'license_number' => 'L-X',
            'region' => 'Oromia',
            'city' => 'X',
        ])->assertForbidden();
    }

    /**
     * The other half of this fix: a queued (status='scheduled') row with
     * related_id = NULL — typical for billing notices and cross-class
     * broadcasts — must show up in /sms-log even when the principal has
     * an active class selected. Before the fix the active-class scope
     * narrowed the listing to that class's students/announcements,
     * silently hiding system-level queued rows that the dashboard's
     * school-wide count happily reported.
     */
    public function test_scheduled_row_with_null_related_id_appears_in_log_under_active_class(): void
    {
        $ctx = $this->actingAsPrincipal();
        // actingAsPrincipal seeds a class — that's the active class via
        // AuthSchool's "first available" fallback when no cookie is set.
        $this->assertNotNull($ctx['class'], 'sanity: principal has an active class');

        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'recipient_phone' => '0911000444',
            'recipient_name' => 'Test Parent',
            'body' => 'Top-up scheduled',
            'status' => 'scheduled',
            'type' => 'custom',
            'related_id' => null,            // ← the bug repro condition
            'scheduled_for' => now()->addHour(),
            'created_at' => now(),
        ]);

        $resp = $this->get('/sms-log')->assertOk();
        $resp->assertSee('Test Parent');
        $resp->assertSee('Top-up scheduled');
    }

    public function test_scheduled_filter_returns_school_wide_queue_for_principal(): void
    {
        $ctx = $this->actingAsPrincipal();

        // Two queued rows — one tied to the active class, one with null
        // related_id. Both must appear under ?status=scheduled.
        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'recipient_phone' => '0911000111',
            'recipient_name' => 'Parent A',
            'body' => 'In-class queued',
            'status' => 'scheduled',
            'type' => 'absent',
            'related_id' => $ctx['class']->id, // not actually a student id, but enough for assert
            'scheduled_for' => now()->addHour(),
            'created_at' => now(),
        ]);
        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'recipient_phone' => '0911000222',
            'recipient_name' => 'Parent B',
            'body' => 'System queued',
            'status' => 'scheduled',
            'type' => 'custom',
            'related_id' => null,
            'scheduled_for' => now()->addHour(),
            'created_at' => now(),
        ]);

        $resp = $this->get('/sms-log?status=scheduled')->assertOk();
        $resp->assertSee('Parent A');
        $resp->assertSee('Parent B');
    }
}

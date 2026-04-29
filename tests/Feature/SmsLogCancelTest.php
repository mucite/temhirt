<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\School;
use App\Models\SmsMessage;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cancellation flow for status='scheduled' SMS rows. The route surfaces
 * the deliver-scheduled-sms invariant: rows the worker hasn't claimed
 * yet can be aborted; rows already in flight cannot.
 */
class SmsLogCancelTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scheduledRow(string $schoolId, ?string $sentBy = null): SmsMessage
    {
        return SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'recipient_name' => 'Parent',
            'recipient_phone' => '+251911000222',
            'body' => 'Test body',
            'type' => 'announce',
            'status' => 'scheduled',
            'scheduled_for' => now()->addHours(8),
            'sent_by' => $sentBy,
            'created_at' => now(),
        ]);
    }

    public function test_principal_can_cancel_a_scheduled_sms_in_their_school(): void
    {
        $ctx = $this->actingAsPrincipal();
        $row = TenantContext::runWithout(fn () => $this->scheduledRow($ctx['school']->id));

        $this->post('/sms-log/'.$row->id.'/cancel')
            ->assertRedirect();

        $this->assertSame('cancelled', SmsMessage::where('id', $row->id)->value('status'));
    }

    public function test_teacher_can_cancel_only_their_own_scheduled_sms(): void
    {
        $ctx = $this->actingAsTeacher();

        // Same school, but originated by someone else (sent_by=null
        // simulates the worker / system path).
        $foreignRow = TenantContext::runWithout(fn () => $this->scheduledRow($ctx['school']->id));

        $this->post('/sms-log/'.$foreignRow->id.'/cancel')->assertForbidden();
        $this->assertSame('scheduled', SmsMessage::where('id', $foreignRow->id)->value('status'),
            'teacher must not be able to cancel another user-originated row');

        // Their own row → allowed.
        $ownRow = TenantContext::runWithout(fn () => $this->scheduledRow($ctx['school']->id, $ctx['user']->id));
        $this->post('/sms-log/'.$ownRow->id.'/cancel')->assertRedirect();
        $this->assertSame('cancelled', SmsMessage::where('id', $ownRow->id)->value('status'));
    }

    public function test_cross_school_cancel_attempt_returns_404(): void
    {
        $a = $this->actingAsPrincipal();

        // Row in a different school (TenantContext::runWithout because
        // BelongsToSchool would refuse the cross-tenant write).
        $otherSchoolId = (string) Str::uuid();
        School::create([
            'id' => $otherSchoolId, 'name' => 'Other', 'phone' => '0911999000',
            'license_number' => 'L', 'region' => 'AA', 'city' => 'AA',
            'kyc_status' => 'verified', 'plan' => 'trial', 'trial_ends_at' => now()->addDays(7),
        ]);
        $foreign = TenantContext::runWithout(fn () => $this->scheduledRow($otherSchoolId));

        $this->post('/sms-log/'.$foreign->id.'/cancel')->assertNotFound();

        // Cross-tenant SELECT — bypass BelongsToSchool's read scope so the
        // assertion can actually see the row in school B. The previous
        // tests don't need this because their rows live in the test
        // session's own school.
        $status = TenantContext::runWithout(fn () => SmsMessage::where('id', $foreign->id)->value('status'));
        $this->assertSame('scheduled', $status);
    }

    public function test_related_filter_scopes_to_one_announcement(): void
    {
        $ctx = $this->actingAsPrincipal();

        // Two announcements in the same school, with one SMS row each.
        $annA = Announcement::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'title' => 'A', 'body' => 'A body', 'type' => 'general',
            'status' => 'sent', 'sent_at' => now(), 'sent_count' => 1,
            'created_by' => $ctx['user']->id, 'created_at' => now(),
        ]);
        $annB = Announcement::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'title' => 'B', 'body' => 'B body', 'type' => 'general',
            'status' => 'sent', 'sent_at' => now(), 'sent_count' => 1,
            'created_by' => $ctx['user']->id, 'created_at' => now(),
        ]);
        $rowA = $this->scheduledRow($ctx['school']->id);
        $rowA->update(['related_id' => $annA->id, 'body' => 'parent meeting Friday']);
        $rowB = $this->scheduledRow($ctx['school']->id);
        $rowB->update(['related_id' => $annB->id, 'body' => 'school closed Eid']);

        // ?related=A → only A's row visible.
        $this->get('/sms-log?related='.$annA->id)
            ->assertOk()
            ->assertSee('parent meeting Friday')
            ->assertDontSee('school closed Eid');

        // ?related=B → only B's row visible.
        $this->get('/sms-log?related='.$annB->id)
            ->assertOk()
            ->assertSee('school closed Eid')
            ->assertDontSee('parent meeting Friday');
    }

    public function test_cancel_is_too_late_when_worker_already_claimed_row(): void
    {
        $ctx = $this->actingAsPrincipal();
        $row = TenantContext::runWithout(fn () => $this->scheduledRow($ctx['school']->id));

        // Simulate the deliver-scheduled-sms worker advancing the row to
        // 'pending' moments before our cancel request lands. The cancel
        // must NOT flip it back; it returns the "too late" error and the
        // row keeps its claimed status.
        TenantContext::runWithout(fn () => SmsMessage::where('id', $row->id)
            ->update(['status' => 'pending']));

        $this->post('/sms-log/'.$row->id.'/cancel')
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('pending', SmsMessage::where('id', $row->id)->value('status'),
            'a row already in flight must keep its claimed status — cancel must not roll it back');
    }
}

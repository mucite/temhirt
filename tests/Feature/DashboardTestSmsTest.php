<?php

namespace Tests\Feature;

use App\Models\SmsMessage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Coverage for the principal-dashboard "Send test SMS to my phone"
 * button — the live-demo trigger sales relies on for first-meeting
 * close. Counts as an SMS-billing path under the
 * subscription-tests-required rule.
 */
class DashboardTestSmsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_principal_with_phone_can_send_test_sms_to_self(): void
    {
        // Wednesday 08:00 Addis Ababa — comfortably inside the
        // 06:00–17:30 send window so the gate doesn't defer the row.
        Carbon::setTestNow('2026-04-15 05:00:00');

        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];

        $this->post('/dashboard/test-sms')
            ->assertRedirect()
            ->assertSessionHas('toast');

        // The SMS row landed against the principal's own phone, with the
        // dashboard_test template's type ('custom'), and was attributed
        // to the principal as both sender and recipient (it's a self-send).
        $row = SmsMessage::where('school_id', $ctx['school']->id)
            ->where('type', 'custom')
            ->first();
        $this->assertNotNull($row, 'a test-SMS row must be written to the audit log');
        $this->assertSame('sent', $row->status, 'in-window self-send must reach the gateway');
        $this->assertSame($principal->id, $row->sent_by);
        $this->assertStringContainsString('Temhirt', $row->body,
            'body must come from the dashboard_test template, not a fallback');
    }

    public function test_principal_without_phone_gets_error_not_send(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');

        $this->actingAsPrincipal([
            // null phone simulates the rare case of a principal who
            // hasn't filled in their own contact yet.
            'user' => ['phone' => null],
        ]);

        $this->post('/dashboard/test-sms')
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, SmsMessage::query()->count(),
            'no SMS row may be written when the principal has no phone');
    }

    public function test_test_sms_counts_against_school_monthly_bucket(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');
        $ctx = $this->actingAsPrincipal();

        $this->post('/dashboard/test-sms')->assertRedirect();

        // The audit row exists with school_id set; BillingGate's monthly
        // counter reads off the same table, so subsequent broadcast
        // attempts will see this send count toward the bucket. Assert
        // the row is unambiguously billable (status='sent', not
        // 'skipped' / 'scheduled' which billing won't count yet).
        $this->assertSame(1, SmsMessage::where('school_id', $ctx['school']->id)
            ->where('status', 'sent')->count());
    }
}

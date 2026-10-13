<?php

namespace Tests\Feature;

use App\Jobs\DeliverDueSms;
use App\Models\SmsMessage;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Per-row resend on /sms-log for SMS that expired past their freshness
 * window. The resend writes a brand-new row that goes through the
 * normal queue — same gates as a fresh compose. The original 'skipped'
 * row is preserved so the audit trail keeps integrity.
 *
 * Covers grades, fees, notes, and any other 1:1 SMS type. Announcements
 * have their own batched follow-up flow on the announcements list;
 * this row-level path is the simpler equivalent for the rest.
 */
class SmsLogResendExpiredTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function expiredRow(string $schoolId, string $type = 'grade', ?string $sentBy = null): SmsMessage
    {
        // Direct insert with the full marker text the controller and
        // service both check against — substring 'expired before
        // delivery' is what gates the resend path.
        $row = null;
        TenantContext::runWithout(function () use (&$row, $schoolId, $type, $sentBy) {
            $row = SmsMessage::create([
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'recipient_name' => 'Parent',
                'recipient_phone' => '+251911000222',
                'body' => 'Liya scored 80/100 on the math quiz.',
                'type' => $type,
                'status' => 'skipped',
                'error_message' => 'Message expired before delivery — past its freshness window',
                'sent_by' => $sentBy,
                'created_at' => now()->subDays(3),
            ]);
        });

        /** @var SmsMessage $row */
        return $row;
    }

    public function test_principal_can_resend_an_expired_row_into_the_queue(): void
    {
        // Wed 17:30 Addis (= 14:30 UTC). Past evening-push hour, in
        // window → previewOutcome('grade') returns 'send', so the
        // resend's scheduled_for ≈ now() and a DeliverDueSms job ships
        // it without waiting for the hourly sweep.
        Carbon::setTestNow('2026-04-15 14:30:00');
        Queue::fake([DeliverDueSms::class]);
        $ctx = $this->actingAsPrincipal();
        $stale = $this->expiredRow($ctx['school']->id);

        $this->post('/sms-log/'.$stale->id.'/resend')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Original stays as audit — the freshness pledge isn't broken
        // by retrofitting; we ship a NEW row.
        $this->assertSame('skipped', SmsMessage::find($stale->id)->status);

        // A fresh row exists for the same recipient + body, status=
        // scheduled, scheduled_for ≈ now, related_id preserved.
        $fresh = SmsMessage::where('school_id', $ctx['school']->id)
            ->where('recipient_phone', $stale->recipient_phone)
            ->where('id', '!=', $stale->id)
            ->first();
        $this->assertNotNull($fresh, 'a brand-new SMS row must be written for the resend');
        $this->assertSame('scheduled', $fresh->status);
        $this->assertSame($stale->body, $fresh->body, 'resend keeps the original message body');
        $this->assertSame($ctx['user']->id, $fresh->sent_by,
            'sent_by attributes the resend to whoever clicked the button');
        Queue::assertPushed(DeliverDueSms::class);
    }

    public function test_resending_twice_queues_only_one_copy(): void
    {
        Carbon::setTestNow('2026-04-15 14:30:00');
        $ctx = $this->actingAsPrincipal();
        $stale = $this->expiredRow($ctx['school']->id);

        $this->post('/sms-log/'.$stale->id.'/resend')->assertSessionHas('toast');
        $this->post('/sms-log/'.$stale->id.'/resend')->assertSessionHas('error');

        $this->assertSame(1, SmsMessage::where('school_id', $ctx['school']->id)
            ->where('id', '!=', $stale->id)->count());
    }

    public function test_resend_at_quiet_hours_defers_to_next_window(): void
    {
        // Wed 22:00 Addis = 19:00 UTC. Outside the 06:00–21:00 window.
        // grade is evening-push, so previewOutcome → 'defer-evening',
        // scheduled_for = next 17:00 (Thursday). The resend respects
        // the same timing rules that protect parents from late pings —
        // the principal acknowledged the miss but didn't unlock a
        // bypass.
        Carbon::setTestNow('2026-04-15 19:00:00');
        $ctx = $this->actingAsPrincipal();
        $stale = $this->expiredRow($ctx['school']->id);

        $this->post('/sms-log/'.$stale->id.'/resend')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $fresh = SmsMessage::where('school_id', $ctx['school']->id)
            ->where('id', '!=', $stale->id)
            ->first();
        $this->assertNotNull($fresh);

        $when = CarbonImmutable::parse($fresh->scheduled_for)
            ->setTimezone('Africa/Addis_Ababa');
        $this->assertSame('17:00', $when->format('H:i'),
            'an evening-push resend at 22:00 Wed must target Thursday 17:00, not now');
        $this->assertSame('Thursday', $when->format('l'));
    }

    public function test_resend_route_refuses_non_expired_rows(): void
    {
        // A failed-but-not-expired row (e.g., gateway error) shouldn't
        // be a resend target — the rule is "expired only" because that's
        // the path where the platform gave up and the principal is the
        // one with the context to retry.
        Carbon::setTestNow('2026-04-15 14:30:00');
        $ctx = $this->actingAsPrincipal();

        $row = null;
        TenantContext::runWithout(function () use (&$row, $ctx) {
            $row = SmsMessage::create([
                'id' => (string) Str::uuid(),
                'school_id' => $ctx['school']->id,
                'recipient_name' => 'P', 'recipient_phone' => '+251911000333',
                'body' => 'gateway hiccup', 'type' => 'grade',
                'status' => 'failed',
                'error_message' => 'gateway timeout',
                'created_at' => now(),
            ]);
        });

        $this->post('/sms-log/'.$row->id.'/resend')
            ->assertRedirect()
            ->assertSessionHas('error');

        // No new row written.
        $this->assertSame(1, SmsMessage::where('school_id', $ctx['school']->id)->count());
    }

    public function test_teacher_cannot_resend_someone_elses_expired_row(): void
    {
        // Same ownership rule as cancelScheduled — teachers act on
        // their own SMS only. Crafted POST against a row sent_by
        // someone else gets 403, no row written.
        Carbon::setTestNow('2026-04-15 14:30:00');
        $teacherCtx = $this->actingAsTeacher();
        // sent_by=null means the row has no author the teacher matches —
        // ownership check fires (`$row->sent_by !== $me->id`) → 403.
        $stale = $this->expiredRow($teacherCtx['school']->id, sentBy: null);

        $this->post('/sms-log/'.$stale->id.'/resend')->assertForbidden();
        $this->assertSame(1, SmsMessage::where('school_id', $teacherCtx['school']->id)->count(),
            'a forbidden resend must not write a new row');
    }
}

<?php

namespace Tests\Unit;

use App\Models\School;
use App\Models\SmsMessage;
use App\Services\BillingGate;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\FakeSmsGateway;
use Tests\TestCase;

class SmsServiceTest extends TestCase
{
    use RefreshDatabase;

    private function school(array $attrs = []): School
    {
        return School::create(array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'Sch',
            'phone' => '0911000111',
            'license_number' => 'L',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ], $attrs));
    }

    private function svc(): SmsService
    {
        return $this->app->make(SmsService::class);
    }

    private function gateway(): FakeSmsGateway
    {
        // TestCase::setUp() swaps the SmsGateway binding for FakeSmsGateway
        // (via $this->app->instance), so the make() resolves to that
        // concrete class regardless of the AppServiceProvider's
        // dev-mode NullGateway fallback. Tell phpstan the runtime fact
        // by checking the type — also catches a future refactor that
        // forgets to install the fake.
        $g = $this->app->make(SmsGateway::class);
        Assert::assertInstanceOf(FakeSmsGateway::class, $g);

        return $g;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sunday_quiet_hours_defer_logs_scheduled_no_gateway(): void
    {
        // Pin to a Sunday in Addis Ababa. Per the engaging-UX principle
        // we defer Sunday sends to Monday's 06:00 window opening (via
        // the every-five-min deliver-scheduled-sms task) instead of
        // refusing the row outright. The gateway is still untouched in
        // the request thread — that's the whole point.
        Carbon::setTestNow('2026-04-19 09:00:00');  // Sunday
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok'], 'Sunday quiet must defer, not refuse');
        $this->assertTrue($r['deferred'] ?? false);
        $this->assertSame('scheduled', SmsMessage::where('id', $r['id'])->value('status'));
        $scheduledFor = SmsMessage::where('id', $r['id'])->value('scheduled_for');
        $this->assertNotNull($scheduledFor);
        // Next window open from a Sunday must be Monday — Sunday-of-Sunday
        // would still be quiet, so the candidate skips.
        $this->assertSame('Monday', CarbonImmutable::parse($scheduledFor)->format('l'),
            'Sunday-deferred row must land on Monday, not the same Sunday at 06:00');
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'deferred sends must not touch the gateway in the request thread');
    }

    public function test_billing_gate_inactive_logs_failed_and_blocks_gateway(): void
    {
        // Wednesday 17:30 Addis Ababa = 14:30 UTC. Past the evening-push
        // hold (17:00) so grade_result fires immediately rather than
        // scheduling for evening — we want the billing gate to be the
        // rejecter under test, not the evening-push deferral.
        Carbon::setTestNow('2026-04-15 14:30:00');
        $s = $this->school([
            'plan' => 'trial',
            'trial_ends_at' => now()->subDay(),  // expired
        ]);

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        $this->assertFalse($r['ok']);
        $this->assertSame('failed', SmsMessage::where('id', $r['id'])->value('status'));
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'inactive plan must block gateway call');
    }

    public function test_cooldown_blocks_second_send_to_same_recipient_with_skipped_status(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');  // Wednesday, mid-morning
        $s = $this->school();

        // tuition_overdue (type=fee) has a 24h cooldown to the same phone —
        // a principal mashing the reminder button at 8:00 / 8:01 / 8:02
        // shouldn't blast the parent three times. (absent_alert by contrast
        // has no cooldown — same kid can be absent two days running.)
        $args = ['childName' => 'Liya', 'note' => '', 'schoolPhone' => $s->phone, 'schoolName' => $s->name];

        $r1 = $this->svc()->send($s->id, 'Parent', '0911000222', 'tuition_overdue', $args);
        $this->assertTrue($r1['ok']);

        $r2 = $this->svc()->send($s->id, 'Parent', '0911000222', 'tuition_overdue', $args);
        $this->assertFalse($r2['ok']);
        $this->assertSame('skipped', SmsMessage::where('id', $r2['id'])->value('status'));
        // First call hit the gateway, second did not.
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
    }

    public function test_per_recipient_daily_cap_blocks_after_eight_sends_to_same_phone(): void
    {
        // 17:30 Addis (past evening-push hold) so grade_result fires
        // immediately. Before the evening-push hour all 9 sends would
        // schedule for 17:00 instead of hitting the gateway, defeating
        // the test's intent.
        Carbon::setTestNow('2026-04-15 14:30:00');
        $s = $this->school();

        // grade_result has no cooldown but is subject to the per-recipient
        // daily cap (RECIPIENT_DAILY_CAP = 8). Send 8 successfully; the
        // 9th must skip with the daily-cap reason.
        $args = ['childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name];

        for ($i = 0; $i < 8; $i++) {
            $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', $args);
            $this->assertTrue($r['ok'], "send #{$i} should succeed under daily cap");
        }

        $blocked = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', $args);
        $this->assertFalse($blocked['ok']);
        $this->assertSame('skipped', SmsMessage::where('id', $blocked['id'])->value('status'));
        $this->assertSame(8, $this->gateway()->countOfKind('send'),
            'gateway must see exactly 8 calls, not 9');
    }

    public function test_send_per_recipient_makes_one_bulk_call_for_n_recipients(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');
        $s = $this->school();

        $recipients = [];
        for ($i = 0; $i < 5; $i++) {
            $recipients[] = [
                'name' => "Parent {$i}",
                'phone' => '091100020'.$i,
                'language' => 'am',
                'vars' => ['childName' => "Kid {$i}"],
                'relatedId' => (string) Str::uuid(),
            ];
        }

        $result = $this->svc()->sendPerRecipient($s->id, $recipients, 'absent_alert', [
            'schoolName' => $s->name, 'schoolPhone' => $s->phone,
        ]);

        $this->assertSame(5, $result['succeeded']);
        $this->assertSame(0, $result['failed']);
        // The whole point: one call to the gateway, not five.
        $this->assertSame(1, $this->gateway()->countOfKind('bulkSendPersonalized'));
        $this->assertSame(0, $this->gateway()->countOfKind('send'));

        // Each pending row got promoted to 'sent'.
        $this->assertSame(5, SmsMessage::where('school_id', $s->id)->where('status', 'sent')->count());
        // Five distinct phones in the single call payload.
        $payload = $this->gateway()->calls[0]['payload'];
        $this->assertCount(5, $payload['items']);
        $this->assertCount(5, array_unique(array_column($payload['items'], 'phone')));
    }

    public function test_send_per_recipient_with_one_recipient_uses_send_endpoint(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');
        $s = $this->school();

        $this->svc()->sendPerRecipient($s->id, [[
            'name' => 'Parent',
            'phone' => '0911000222',
            'language' => 'am',
            'vars' => ['childName' => 'Liya'],
        ]], 'absent_alert', [
            'schoolName' => $s->name, 'schoolPhone' => $s->phone,
        ]);

        // bulk_send_personalized misbehaves on single-entry payloads; the
        // service routes single recipients through /api/send.
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
        $this->assertSame(0, $this->gateway()->countOfKind('bulkSendPersonalized'));
    }

    public function test_after_hours_send_is_scheduled_for_next_window(): void
    {
        // 19:00 UTC = 22:00 Addis Ababa Wednesday. Past 21:00, so the
        // window-end rule fires. Per the engaging-UX principle the row
        // is scheduled (not skipped). For grade_result (evening-push
        // type), defer target is the next 17:00 — Thursday 17:00 Addis
        // — so the parent reads it when the kid is home.
        Carbon::setTestNow('2026-04-15 19:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok'], 'after-hours weekday send must succeed via deferral');
        $this->assertTrue($r['deferred'] ?? false);
        $this->assertSame('scheduled', SmsMessage::where('id', $r['id'])->value('status'));
        $this->assertNotNull(SmsMessage::where('id', $r['id'])->value('scheduled_for'),
            'scheduled rows must carry a scheduled_for timestamp for the worker to filter on');
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'deferred sends must not call the gateway in the request thread');
    }

    public function test_deliver_due_walks_scheduled_rows_and_calls_gateway(): void
    {
        // Step 1: at 22:00 Addis Wednesday, four grade_result sends defer
        // — grade SMS is fine to deliver next morning ("Liya scored 80/100"
        // is still relevant). absent_alert is intentionally same-day-only
        // and would skip here instead — see test_absent_alert_is_skipped_
        // not_scheduled_when_window_crosses_calendar_day for that path.
        Carbon::setTestNow('2026-04-15 19:00:00'); // 22:00 Addis Wed
        $s = $this->school();
        for ($i = 0; $i < 4; $i++) {
            $r = $this->svc()->send($s->id, "Parent $i", '091100099'.$i, 'grade_result', [
                'childName' => "Kid $i", 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
                'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
            ]);
            $this->assertTrue($r['ok']);
            $this->assertSame('scheduled', SmsMessage::where('id', $r['id'])->value('status'));
        }
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'at compose time the gateway must stay untouched — the scheduler delivers later');

        // Step 2: jump to Thursday 17:30 Addis (= 14:30 UTC). grade_result
        // is evening-push, so the 4 rows scheduled at 22:00 Wed targeted
        // Thu 17:00 (not 06:00) — we have to be past 17:00 for deliverDue
        // to claim them. deliverDue() picks up all 4 due rows, hands each
        // to the (fake) gateway, and flips every row to status='sent'.
        Carbon::setTestNow('2026-04-16 14:30:00');
        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 4, 'sent' => 4, 'failed' => 0], $result);
        $this->assertSame(4, $this->gateway()->countOfKind('send'),
            'one gateway call per due row');
        $this->assertSame(4, SmsMessage::where('school_id', $s->id)->where('status', 'sent')->count());
        $this->assertSame(0, SmsMessage::where('school_id', $s->id)->where('status', 'scheduled')->count(),
            'no scheduled rows should remain after the worker drains them');
    }

    public function test_deliver_due_is_idempotent_under_concurrent_ticks(): void
    {
        // Schedule a send.
        Carbon::setTestNow('2026-04-15 19:00:00'); // Wed 22:00 Addis
        $s = $this->school();
        $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        // Two scheduler ticks racing each other inside the same
        // window-open second. Atomic claim (UPDATE … WHERE status =
        // 'scheduled') must let exactly one tick own the row; the
        // loser's claim affects 0 rows and skips. Result: exactly one
        // gateway call, no duplicate parent SMS. Past Thu 17:00 since
        // grade_result targets evening-push.
        Carbon::setTestNow('2026-04-16 14:30:00'); // Thu 17:30 Addis
        $a = $this->svc()->deliverDue();
        $b = $this->svc()->deliverDue();

        $this->assertSame(1, $a['sent'] + $b['sent'],
            'exactly one of two racing ticks may deliver each scheduled row');
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
    }

    public function test_deliver_due_marks_failed_when_billing_lapsed_after_scheduling(): void
    {
        // School schedules an SMS while paid. Plan lapses to trial-expired
        // before the worker runs. Per the engaging-UX rules, billing
        // remains a hard refusal — we don't ship gateway sends without
        // a paid plan, so the row flips to status='failed' and the
        // gateway is left untouched.
        Carbon::setTestNow('2026-04-15 19:00:00');
        $s = $this->school();
        $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        // Lapse the school's trial — flush BillingGate's static memo so
        // the worker re-resolves the new state.
        $s->update(['plan' => 'trial', 'trial_ends_at' => now()->subDay()]);
        BillingGate::flush();

        // Past Thu 17:00 — grade_result evening-push target.
        Carbon::setTestNow('2026-04-16 14:30:00');
        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 1, 'sent' => 0, 'failed' => 1], $result);
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'an inactive plan must not lead to gateway sends at delivery time');
    }

    public function test_absent_alert_is_skipped_not_scheduled_when_window_crosses_calendar_day(): void
    {
        // Wednesday 22:00 Addis. nextWindowOpen() lands on Thursday 06:00.
        // For absent_alert (Templates::SAME_DAY_DEFERRAL_TYPES), the
        // cross-day deferral is meaningless — a "Liya was absent yesterday"
        // SMS at 06:00 the next morning is archaeology. Defer rule is
        // skipped; row goes status='skipped' so the audit reflects that
        // we deliberately didn't send.
        Carbon::setTestNow('2026-04-15 19:00:00'); // 22:00 Addis Wed
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'absent_alert', [
            'childName' => 'Liya', 'schoolName' => $s->name, 'schoolPhone' => $s->phone,
        ]);

        $this->assertFalse($r['ok'], 'cross-day deferral of an absent_alert must refuse, not silently schedule');
        $this->assertSame('skipped', SmsMessage::where('id', $r['id'])->value('status'));
        $this->assertNull(SmsMessage::where('id', $r['id'])->value('scheduled_for'));
    }

    public function test_absent_alert_defers_when_today_window_still_opens_later(): void
    {
        // Wednesday 04:00 Addis — quiet (before 06:00) but the next
        // window is the SAME calendar day. Same-day-only types are
        // happy with that and the row schedules as normal.
        Carbon::setTestNow('2026-04-15 01:00:00'); // 04:00 Addis Wed
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'absent_alert', [
            'childName' => 'Liya', 'schoolName' => $s->name, 'schoolPhone' => $s->phone,
        ]);

        $this->assertTrue($r['ok']);
        $this->assertSame('scheduled', SmsMessage::where('id', $r['id'])->value('status'));
    }

    public function test_before_window_send_is_scheduled_for_today_window_open(): void
    {
        // 02:00 UTC = 05:00 Addis Ababa, before the 06:00 start. Same
        // engaging-UX rule: defer to the *same* day's 06:00 (not skip).
        Carbon::setTestNow('2026-04-15 02:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok']);
        $this->assertTrue($r['deferred'] ?? false);
        $this->assertSame('scheduled', SmsMessage::where('id', $r['id'])->value('status'));
    }

    public function test_phone_otp_template_bypasses_quiet_hours_after_window(): void
    {
        // 22:00 Addis (after-hours) AND Sunday — both quiet rules active.
        // Auth flows still need to fire so a midnight signup works.
        Carbon::setTestNow('2026-04-19 19:00:00'); // Sunday 22:00 Addis
        $s = $this->school();

        $r = $this->svc()->send($s->id, $s->name, '0911000222', 'phone_otp', [
            'code' => '123456', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok'], 'phone_otp must send any time of day, any day');
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
    }

    public function test_password_reset_template_bypasses_quiet_hours(): void
    {
        Carbon::setTestNow('2026-04-19 19:00:00'); // Sunday 22:00 Addis
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Hiwot', '0911000222', 'password_reset', [
            'name' => 'Hiwot', 'code' => 'RESET123', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok'], 'password_reset must bypass quiet hours');
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
    }

    public function test_send_per_recipient_marks_all_failed_on_gateway_failure(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');
        $s = $this->school();
        $this->gateway()->shouldFail = true;

        $r = $this->svc()->sendPerRecipient($s->id, [
            ['name' => 'A', 'phone' => '0911000201', 'language' => 'am', 'vars' => ['childName' => 'A']],
            ['name' => 'B', 'phone' => '0911000202', 'language' => 'am', 'vars' => ['childName' => 'B']],
        ], 'absent_alert', ['schoolName' => $s->name, 'schoolPhone' => $s->phone]);

        $this->assertSame(0, $r['succeeded']);
        $this->assertSame(2, $r['failed']);
        $this->assertSame(2, SmsMessage::where('school_id', $s->id)->where('status', 'failed')->count());
        $this->assertSame(0, SmsMessage::where('school_id', $s->id)->where('status', 'sent')->count());
    }
}

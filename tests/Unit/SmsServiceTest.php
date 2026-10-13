<?php

namespace Tests\Unit;

use App\Jobs\DeliverDueSms;
use App\Models\School;
use App\Models\SmsMessage;
use App\Services\BillingGate;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_deliver_due_flags_more_when_a_school_fills_its_batch(): void
    {
        // Three rows due, batch of two: the first pass ships two and says
        // there's more, the second ships the last one and says done.
        // DeliverDueSms re-runs on 'more' instead of leaving the tail for
        // the next hourly sweep.
        Carbon::setTestNow('2026-04-15 19:00:00'); // 22:00 Addis Wed
        $s = $this->school();
        for ($i = 0; $i < 3; $i++) {
            $this->svc()->send($s->id, "Parent $i", '091100099'.$i, 'grade_result', [
                'childName' => "Kid $i", 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
                'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
            ]);
        }

        Carbon::setTestNow('2026-04-16 14:30:00'); // Thu 17:30 Addis
        $this->assertSame(['claimed' => 2, 'sent' => 2, 'failed' => 0, 'more' => true], $this->svc()->deliverDue(2));
        $this->assertSame(['claimed' => 1, 'sent' => 1, 'failed' => 0, 'more' => false], $this->svc()->deliverDue(2));
    }

    public function test_deliver_due_job_requeues_itself_until_the_tail_drains(): void
    {
        Carbon::setTestNow('2026-04-15 19:00:00'); // 22:00 Addis Wed
        $s = $this->school();
        for ($i = 0; $i < 3; $i++) {
            $this->svc()->send($s->id, "Parent $i", '091100099'.$i, 'grade_result', [
                'childName' => "Kid $i", 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
                'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
            ]);
        }

        // Sync queue: the re-dispatch runs inline, so one dispatch drains
        // all three rows across two passes.
        Carbon::setTestNow('2026-04-16 14:30:00'); // Thu 17:30 Addis
        DeliverDueSms::dispatch(2);

        $this->assertSame(3, SmsMessage::where('school_id', $s->id)->where('status', 'sent')->count());
        $this->assertSame(2, $this->gateway()->countOfKind('bulkSendPersonalized') + $this->gateway()->countOfKind('send'));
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
        // Thu 17:00 (not 06:00). deliverDue() now batches the school's 4
        // due rows into a single bulk gateway call instead of four singles
        // — that's the throughput unlock that lets multi-school evening
        // pushes drain inside the daily 17:00–21:00 window.
        Carbon::setTestNow('2026-04-16 14:30:00');
        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 4, 'sent' => 4, 'failed' => 0, 'more' => false], $result);
        $this->assertSame(1, $this->gateway()->countOfKind('bulkSendPersonalized'),
            'all 4 rows for one school must collapse into a single bulk gateway call');
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'deliverDue must not fall back to per-row sends for the bulk path');
        $this->assertCount(4, $this->gateway()->calls[0]['payload']['items'],
            'the bulk payload must carry every row in the school batch');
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
        // Single-row ticks route through /api/send because the gateway's
        // bulk endpoint misbehaves on a one-entry payload — same escape
        // sendPerRecipient uses. So this is a `send` call, not a bulk.
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
        $this->assertSame(0, $this->gateway()->countOfKind('bulkSendPersonalized'));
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

        $this->assertSame(['claimed' => 1, 'sent' => 0, 'failed' => 1, 'more' => false], $result);
        $this->assertSame(0, $this->gateway()->countOfKind('bulkSendPersonalized'),
            'an inactive plan must not lead to gateway sends at delivery time');
        $this->assertSame(0, $this->gateway()->countOfKind('send'));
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

    public function test_deliver_due_groups_per_school_into_separate_bulk_calls(): void
    {
        // Two schools each accumulate evening-push grade SMS during Wed
        // working hours. The 22:00 deferral lands all 6 rows on Thu 17:00.
        // The throughput unlock — and the whole reason this commit exists
        // — is that when deliverDue picks them up after Thu 17:00, school
        // A's 4 rows go in ONE bulk call and school B's 2 rows go in
        // ANOTHER, instead of 6 separate per-row sends. That's the
        // difference between draining in one tick vs taking 30 minutes
        // sequentially when 5+ schools all hit the same evening burst.
        Carbon::setTestNow('2026-04-15 19:00:00'); // Wed 22:00 Addis
        $sa = $this->school(['name' => 'School A']);
        $sb = $this->school(['name' => 'School B']);

        for ($i = 0; $i < 4; $i++) {
            $this->svc()->send($sa->id, "Parent A$i", '091100040'.$i, 'grade_result', [
                'childName' => "KidA$i", 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
                'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $sa->name,
            ]);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->svc()->send($sb->id, "Parent B$i", '091100041'.$i, 'grade_result', [
                'childName' => "KidB$i", 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
                'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $sb->name,
            ]);
        }

        Carbon::setTestNow('2026-04-16 14:30:00'); // Thu 17:30 Addis
        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 6, 'sent' => 6, 'failed' => 0, 'more' => false], $result);
        // Two schools → exactly two bulk calls. NOT one (would lump
        // schools together with the wrong sender), NOT six (per-row).
        $this->assertSame(2, $this->gateway()->countOfKind('bulkSendPersonalized'),
            'each school must get its own bulk campaign so its sender ID + audit trail stays distinct');
        $this->assertSame(4, SmsMessage::where('school_id', $sa->id)->where('status', 'sent')->count());
        $this->assertSame(2, SmsMessage::where('school_id', $sb->id)->where('status', 'sent')->count());
    }

    public function test_deliver_due_marks_only_lapsed_school_failed_during_mixed_run(): void
    {
        // Two schools both have a deferred grade row. School A's plan
        // lapses between schedule and deliver; school B's stays paid.
        // The bulk-grouping path must isolate failure to the lapsed
        // school: A's row → failed (no gateway call), B's row → sent.
        // No "one bad apple sinks the whole batch" cross-contamination.
        Carbon::setTestNow('2026-04-15 19:00:00');
        $sa = $this->school(['name' => 'A']);
        $sb = $this->school(['name' => 'B']);
        $this->svc()->send($sa->id, 'Pa', '0911000301', 'grade_result', [
            'childName' => 'L', 'subject' => 'M', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $sa->name,
        ]);
        $this->svc()->send($sb->id, 'Pb', '0911000302', 'grade_result', [
            'childName' => 'L', 'subject' => 'M', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $sb->name,
        ]);

        $sa->update(['plan' => 'trial', 'trial_ends_at' => now()->subDay()]);
        BillingGate::flush();

        Carbon::setTestNow('2026-04-16 14:30:00');
        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 2, 'sent' => 1, 'failed' => 1, 'more' => false], $result);
        // Only the still-paid school's row gets dispatched. School B has
        // a single row, so it routes through /api/send, not the bulk
        // endpoint — same one-entry-payload escape sendPerRecipient uses.
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
        $this->assertSame(0, $this->gateway()->countOfKind('bulkSendPersonalized'));
        $this->assertSame('failed', SmsMessage::where('school_id', $sa->id)->value('status'));
        $this->assertSame('sent', SmsMessage::where('school_id', $sb->id)->value('status'));
    }

    public function test_roll_over_undelivered_bumps_overdue_scheduled_rows_by_24h(): void
    {
        // 21:01 Addis Thursday — the daily rollover sweep fires after the
        // send window closes. Three rows missed today's 17:00–21:00 drain
        // (gateway hiccup, multi-school storm, etc.) and stayed
        // status='scheduled'. Without rollover they'd fire at the next
        // 06:00 cron tick — meaning evening-push grades would arrive as
        // dawn alerts the next morning. With rollover, scheduled_for jumps
        // to tomorrow's same wall-clock 17:00, preserving the
        // family-is-home timing.
        Carbon::setTestNow('2026-04-16 18:01:00'); // Thu 21:01 Addis

        $s = $this->school();
        $originalAt = CarbonImmutable::parse('2026-04-16 14:00:00'); // Thu 17:00 Addis
        $rowIds = [];
        for ($i = 0; $i < 3; $i++) {
            $row = SmsMessage::create([
                'id' => (string) Str::uuid(),
                'school_id' => $s->id,
                'recipient_name' => "Parent $i",
                'recipient_phone' => '091100050'.$i,
                'body' => "stalled grade $i",
                'status' => 'scheduled',
                'scheduled_for' => $originalAt,
                'type' => 'custom',
                'created_at' => $originalAt->subHours(5),
            ]);
            $rowIds[] = $row->id;
        }

        $bumped = $this->svc()->rollOverUndelivered();

        $this->assertSame(3, $bumped, 'every overdue scheduled row must be rolled forward');
        foreach ($rowIds as $id) {
            $newWhen = CarbonImmutable::parse(SmsMessage::where('id', $id)->value('scheduled_for'));
            $this->assertTrue($newWhen->equalTo($originalAt->addDay()),
                'rolled-over scheduled_for must be exactly +24h — same wall clock, next day');
            $this->assertSame('scheduled', SmsMessage::where('id', $id)->value('status'),
                'rollover must NOT change status; the row stays in the queue');
        }
    }

    public function test_roll_over_undelivered_leaves_pending_sent_and_future_rows_alone(): void
    {
        // Rollover must only touch overdue scheduled rows. A row already
        // in flight (status=pending), already sent, or scheduled for a
        // future moment must not be bumped — that would either duplicate
        // a message or push back something that's still on track.
        Carbon::setTestNow('2026-04-16 18:01:00');
        $s = $this->school();

        $futureWhen = CarbonImmutable::parse('2026-04-17 14:00:00'); // Fri 17:00 Addis (still in the future)
        $sent = SmsMessage::create([
            'id' => (string) Str::uuid(), 'school_id' => $s->id,
            'recipient_name' => 'P1', 'recipient_phone' => '0911000501',
            'body' => 'sent', 'status' => 'sent',
            'scheduled_for' => null, 'type' => 'custom', 'sent_at' => now(),
        ]);
        $pending = SmsMessage::create([
            'id' => (string) Str::uuid(), 'school_id' => $s->id,
            'recipient_name' => 'P2', 'recipient_phone' => '0911000502',
            'body' => 'pending', 'status' => 'pending',
            'scheduled_for' => null, 'type' => 'custom',
        ]);
        $future = SmsMessage::create([
            'id' => (string) Str::uuid(), 'school_id' => $s->id,
            'recipient_name' => 'P3', 'recipient_phone' => '0911000503',
            'body' => 'future', 'status' => 'scheduled',
            'scheduled_for' => $futureWhen, 'type' => 'custom',
        ]);

        $bumped = $this->svc()->rollOverUndelivered();

        $this->assertSame(0, $bumped, 'no eligible rows → rollover is a no-op');
        $this->assertNull(SmsMessage::where('id', $sent->id)->value('scheduled_for'));
        $this->assertNull(SmsMessage::where('id', $pending->id)->value('scheduled_for'));
        $this->assertTrue(
            CarbonImmutable::parse(SmsMessage::where('id', $future->id)->value('scheduled_for'))
                ->equalTo($futureWhen),
            'a row whose scheduled_for is still in the future must not be bumped'
        );
    }

    /**
     * Bulk-insert N status='sent' rows for the given school, dated to
     * the current day, so BillingGate::status() reads them as today's
     * usage. Faster than $svc->send() for cap-saturation seeds.
     */
    private function seedTodaysSentRows(string $schoolId, int $count): void
    {
        $batch = [];
        for ($i = 0; $i < $count; $i++) {
            $batch[] = [
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'recipient_name' => 'seed',
                'recipient_phone' => '0911999000',
                'body' => 'seeded',
                'type' => 'custom',
                'status' => 'sent',
                'sent_at' => now(),
                'created_at' => now(),
            ];
        }
        DB::table('sms_messages')->insert($batch);
    }

    public function test_deliver_due_partial_sends_when_school_batch_exceeds_remaining_cap(): void
    {
        // Queue 5 evening-push rows against a trial bucket with room for
        // exactly 3 of them. deliverDue must claim only 3, send 3, and
        // leave 2 status='scheduled' for the rollover-to-tomorrow path.
        // Without this guard, yesterday-deferred + today-fresh would push
        // a school past its cap on the morning after a storm.
        //
        // The budget is counted in segments, not rows, so the seed is
        // derived from what a grade row actually costs. It used to seed a
        // flat 297 rows against a "300/day" trial cap — a figure from
        // before the caps moved to segments. Under TRIAL_SEGMENT_CAP (400
        // segments) that left 103 segments free, all 5 rows fitted, and
        // the test failed on every run rather than asserting the partial
        // send it was written for.
        Carbon::setTestNow('2026-04-15 19:00:00'); // Wed 22:00 Addis
        $s = $this->school();

        // Schedule 5 grade rows for Thu 17:00.
        $rowIds = [];
        for ($i = 0; $i < 5; $i++) {
            $r = $this->svc()->send($s->id, "P$i", '091100070'.$i, 'grade_result', [
                'childName' => "K$i", 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
                'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
            ]);
            $rowIds[] = $r['id'];
        }

        $perRow = (int) DB::table('sms_messages')->where('id', $rowIds[0])->value('segments');
        $this->assertGreaterThan(0, $perRow, 'a queued grade row must carry a segment cost');

        // Fill the trial bucket to within three rows of the ceiling.
        $this->seedTodaysSentRows($s->id, BillingGate::TRIAL_SEGMENT_CAP - (3 * $perRow));
        BillingGate::flush();

        Carbon::setTestNow('2026-04-16 14:30:00'); // Thu 17:30 Addis
        BillingGate::flush();
        $result = $this->svc()->deliverDue();

        $this->assertSame(3, $result['sent'], 'must send only what fits in the daily/trial cap');
        $this->assertSame(0, $result['failed']);
        $this->assertSame(3, $result['claimed'],
            'claimed count is the cap-fitting subset, NOT the full due batch');

        // Two rows must remain scheduled — they roll forward via the
        // 21:01 rollover sweep and get retried tomorrow.
        $this->assertSame(2, SmsMessage::whereIn('id', $rowIds)
            ->where('status', 'scheduled')->count(),
            'cap overflow must stay queued, not be silently dropped or marked failed');
        $this->assertSame(3, SmsMessage::whereIn('id', $rowIds)
            ->where('status', 'sent')->count());
    }

    /**
     * Insert rows directly into the queue with status='scheduled' and a
     * past scheduled_for, simulating a row that's already due. Skips
     * svc->send() so we exercise deliverDue's cap-aware path against a
     * fresh DB state set up just before the call.
     *
     * @return array<int, string> the inserted row ids
     */
    private function seedDueScheduledRows(string $schoolId, int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $row = SmsMessage::create([
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'recipient_name' => "Parent $i",
                'recipient_phone' => '091100090'.$i,
                'body' => "stalled $i",
                'status' => 'scheduled',
                'scheduled_for' => now()->subMinutes(30),
                'type' => 'custom',
            ]);
            $ids[] = $row->id;
        }

        return $ids;
    }

    public function test_deliver_due_defers_paid_school_at_cap_instead_of_failing(): void
    {
        // Paid school whose daily/monthly cap is fully spent TODAY.
        // BillingGate reports state='paid_monthly_exhausted' with
        // active=false — but the cap will reset (daily at midnight,
        // monthly at next billing cycle, or anytime on top-up). So the
        // 4 due rows must stay status='scheduled' to roll over via the
        // 21:01 sweep, NOT be marked failed. Marking them failed would
        // silently lose evening-push grades the moment any school had a
        // single 1000-send day. This is the bug the cap-aware claim
        // exists to prevent.
        Carbon::setTestNow('2026-04-16 14:30:00'); // Thu 17:30 Addis
        $s = $this->school([
            'plan' => 'school',
            'current_period_end' => now()->addMonths(3),
            'trial_ends_at' => null,
        ]);

        // 1000 already-sent rows TODAY → dailyRemaining = 0 →
        // effectiveRemaining = min(0, monthlyRemaining + topup) = 0 →
        // active = false, state = paid_monthly_exhausted.
        $this->seedTodaysSentRows($s->id, BillingGate::DAILY_SEGMENT_CAP);
        $rowIds = $this->seedDueScheduledRows($s->id, 4);
        BillingGate::flush();

        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 0, 'sent' => 0, 'failed' => 0, 'more' => false], $result,
            'a paid school at 0 remaining must contribute nothing to the tick — no claim, no fail, no gateway call');
        $this->assertSame(0, $this->gateway()->countOfKind('bulkSendPersonalized'));
        $this->assertSame(0, $this->gateway()->countOfKind('send'));
        // The four rows are still queued under their original scheduled_for;
        // the daily 21:01 rollover will bump them to tomorrow.
        $this->assertSame(4, SmsMessage::whereIn('id', $rowIds)
            ->where('status', 'scheduled')->count(),
            'cap-deferred rows must keep status=scheduled, not silently flip to failed');
    }

    public function test_deliver_due_marks_stale_rows_skipped_not_sent(): void
    {
        // Grade-type rows have a 48h freshness window. A row that's been
        // sitting in the queue past that — for instance, composed Mon
        // 11:00, missed Mon's evening, missed Tue's evening (cap), and
        // is finally being looked at Wed 17:30 — is no longer relevant
        // to ship. Parent has already heard from the kid. Skip it,
        // don't deliver yesterday's grade as today's news.
        Carbon::setTestNow('2026-04-16 14:30:00'); // Thu 17:30 Addis
        $s = $this->school();

        // Row composed 49h ago = past the 48h grade window.
        $stale = SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $s->id,
            'recipient_name' => 'Parent',
            'recipient_phone' => '0911555111',
            'body' => 'stale grade — should never ship',
            'status' => 'scheduled',
            'scheduled_for' => now()->subMinutes(30),
            'type' => 'grade',
            'created_at' => now()->subHours(49),
        ]);

        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 0, 'sent' => 0, 'failed' => 0, 'more' => false], $result,
            'a stale row never claims, never reaches the gateway');
        $this->assertSame(0, $this->gateway()->countOfKind('bulkSendPersonalized'));
        $this->assertSame(0, $this->gateway()->countOfKind('send'));

        $fresh = SmsMessage::find($stale->id);
        $this->assertSame('skipped', $fresh->status,
            'stale rows must move to skipped, not stay in scheduled (would loop) and not be sent');
        $this->assertStringContainsString('expired', (string) $fresh->error_message,
            'the audit trail must record WHY this row was dropped');
    }

    public function test_deliver_due_skips_only_stale_rows_in_a_mixed_school_batch(): void
    {
        // Same school has both stale and fresh queued rows. The stale
        // one falls out as 'skipped' BEFORE the per-school bulk send;
        // the fresh ones still go through one bulk gateway call. No
        // contamination — one bad row doesn't block the rest.
        Carbon::setTestNow('2026-04-16 14:30:00');
        $s = $this->school();

        $stale = SmsMessage::create([
            'id' => (string) Str::uuid(), 'school_id' => $s->id,
            'recipient_name' => 'P0', 'recipient_phone' => '0911555210',
            'body' => 'old', 'status' => 'scheduled',
            'scheduled_for' => now()->subMinutes(30), 'type' => 'grade',
            'created_at' => now()->subHours(60),
        ]);
        $fresh = collect([1, 2])->map(fn ($i) => SmsMessage::create([
            'id' => (string) Str::uuid(), 'school_id' => $s->id,
            'recipient_name' => "P$i", 'recipient_phone' => "091155521$i",
            'body' => "fresh $i", 'status' => 'scheduled',
            'scheduled_for' => now()->subMinutes(30), 'type' => 'grade',
            'created_at' => now()->subHours(2),
        ]));

        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 2, 'sent' => 2, 'failed' => 0, 'more' => false], $result);
        // Two-row bulk for the fresh pair, single skip for the stale.
        $this->assertSame(1, $this->gateway()->countOfKind('bulkSendPersonalized'));
        $this->assertSame('skipped', SmsMessage::find($stale->id)->status);
        foreach ($fresh as $row) {
            $this->assertSame('sent', SmsMessage::find($row->id)->status);
        }
    }

    public function test_deliver_due_keeps_indefinite_freshness_types_alive_indefinitely(): void
    {
        // 'custom' type covers account_changed (security tripwire),
        // OTP verification, and billing alerts — all things where a
        // late delivery is preferable to a dropped one. The freshness
        // map sets these to null = no expiry. A 10-day-old row of
        // type='custom' must still ship, not skip.
        Carbon::setTestNow('2026-04-16 14:30:00');
        $s = $this->school();

        $oldCustom = SmsMessage::create([
            'id' => (string) Str::uuid(), 'school_id' => $s->id,
            'recipient_name' => 'P', 'recipient_phone' => '0911555310',
            'body' => '10-day-old security alert',
            'status' => 'scheduled',
            'scheduled_for' => now()->subMinutes(30), 'type' => 'custom',
            'created_at' => now()->subDays(10),
        ]);

        $result = $this->svc()->deliverDue();

        $this->assertSame(1, $result['sent'], 'custom-type rows must never expire — security and billing trump timeliness');
        $this->assertSame('sent', SmsMessage::find($oldCustom->id)->status);
        // Single-row → /api/send not bulk.
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
    }

    public function test_deliver_due_marks_failed_when_school_truly_lapsed_not_just_cap_hit(): void
    {
        // Truly-lapsed schools (paid_expired, trial_expired, suspended,
        // missing) — as opposed to paid-but-out-of-SMS — must mark their
        // rows failed, not defer. Otherwise the queue grows forever on
        // a school that stopped paying. Distinguishing this from
        // paid_monthly_exhausted is the whole point of the new state-
        // sensitive branch in deliverDue.
        Carbon::setTestNow('2026-04-16 14:30:00');
        // Trial that's date-expired (NOT cap-exhausted). State will be
        // trial_expired with active=false — and crucially state is NOT
        // paid_monthly_exhausted, so my code should fail the rows.
        $s = $this->school(['trial_ends_at' => now()->subDay()]);
        $rowIds = $this->seedDueScheduledRows($s->id, 2);
        BillingGate::flush();

        $result = $this->svc()->deliverDue();

        $this->assertSame(['claimed' => 2, 'sent' => 0, 'failed' => 2, 'more' => false], $result);
        $this->assertSame(0, $this->gateway()->countOfKind('bulkSendPersonalized'));
        $this->assertSame(2, SmsMessage::whereIn('id', $rowIds)
            ->where('status', 'failed')->count(),
            'a truly-lapsed school must drop its rows out of the queue, not roll them forever');
    }

    public function test_invalid_phone_writes_failed_audit_row_instead_of_silently_skipping(): void
    {
        // Compliance: every send attempt must produce an audit row, even
        // when the gate fails before the gateway is touched. The bug
        // this guards: a malformed phone in the student record made
        // SmsService::send return early with no SmsMessage row, so the
        // school had no record that "Send to parent" was even attempted.
        Carbon::setTestNow('2026-04-15 14:30:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', 'not-a-phone', 'teacher_note_to_parent', [
            'childName' => 'Liya', 'message' => 'Hi', 'teacherName' => 'Hiwot',
            'senderRole' => 'principal', 'schoolName' => $s->name,
        ]);

        $this->assertFalse($r['ok']);
        $this->assertNotSame('', $r['id'], 'invalid-phone path must still return an audit id');
        $row = SmsMessage::find($r['id']);
        $this->assertNotNull($row, 'invalid-phone send must still write an audit row');
        $this->assertSame('failed', $row->status);
        $this->assertSame('not-a-phone', $row->recipient_phone,
            'audit must record what was actually attempted, not the normalized null');
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'invalid-phone gate must block gateway call');
    }

    public function test_deliver_due_does_not_let_one_capped_school_starve_the_others(): void
    {
        // School A is at its daily cap with a backlog older than school
        // B's row. A global "oldest N" fetch handed every batch to A's
        // rows (which stay scheduled), so B never sent.
        Carbon::setTestNow('2026-04-16 07:00:00'); // Thu 10:00 Addis
        $a = $this->school(['plan' => 'school', 'current_period_end' => now()->addMonths(3), 'trial_ends_at' => null]);
        $this->seedTodaysSentRows($a->id, BillingGate::DAILY_SEGMENT_CAP);
        $this->seedDueScheduledRows($a->id, 5);
        $b = $this->school();
        [$bRow] = $this->seedDueScheduledRows($b->id, 1);
        SmsMessage::where('id', $bRow)->update(['scheduled_for' => now()->subMinute()]);
        BillingGate::flush();

        $this->svc()->deliverDue(batch: 3);

        $this->assertSame('sent', SmsMessage::find($bRow)->status);
        $this->assertSame(5, SmsMessage::where('school_id', $a->id)->where('status', 'scheduled')->count());
    }

    public function test_deliver_due_sends_nothing_on_sunday(): void
    {
        Carbon::setTestNow('2026-04-19 07:00:00'); // Sun 10:00 Addis
        $s = $this->school();
        [$id] = $this->seedDueScheduledRows($s->id, 1);

        $this->assertSame(0, $this->svc()->deliverDue()['claimed']);
        $this->assertSame('scheduled', SmsMessage::find($id)->status);
    }

    public function test_a_saturday_night_announcement_still_delivers_on_monday_morning(): void
    {
        // Written Sat 21:30 Addis, held to Mon 06:00 — 32.5h later. The
        // 24h announce window counts from the first sendable moment
        // (Mon 06:00), so it must deliver, not expire.
        $s = $this->school();
        $row = SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $s->id,
            'recipient_name' => 'Parent',
            'recipient_phone' => '0911000901',
            'body' => 'School closed Monday',
            'status' => 'scheduled',
            'type' => 'announce',
            'scheduled_for' => Carbon::parse('2026-04-20 03:00:00', 'UTC'),
            'created_at' => Carbon::parse('2026-04-18 18:30:00', 'UTC'),
        ]);

        Carbon::setTestNow('2026-04-20 03:05:00'); // Mon 06:05 Addis
        $this->svc()->deliverDue();

        $this->assertSame('sent', $row->fresh()->status);
    }

    public function test_rollover_skips_sunday(): void
    {
        $s = $this->school();
        $row = SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $s->id,
            'recipient_name' => 'Parent',
            'recipient_phone' => '0911000902',
            'body' => 'Grade',
            'status' => 'scheduled',
            'type' => 'grade',
            'scheduled_for' => Carbon::parse('2026-04-18 14:00:00', 'UTC'), // Sat 17:00 Addis
        ]);

        Carbon::setTestNow('2026-04-18 18:01:00'); // Sat 21:01 Addis
        $this->svc()->rollOverUndelivered();

        // Monday 17:00 Addis, not Sunday.
        $this->assertSame('2026-04-20 14:00:00', $row->fresh()->scheduled_for->utc()->toDateTimeString());
    }

    public function test_rows_stuck_in_pending_are_failed_after_thirty_minutes(): void
    {
        Carbon::setTestNow('2026-04-16 07:00:00');
        $s = $this->school();
        $make = fn ($createdAt) => SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $s->id,
            'recipient_name' => 'Parent',
            'recipient_phone' => '0911000903',
            'body' => 'x',
            'status' => 'pending',
            'type' => 'custom',
            'created_at' => $createdAt,
        ]);
        $stuck = $make(now()->subHour());
        $inFlight = $make(now()->subMinutes(5));

        $this->assertSame(1, $this->svc()->failStuckPending());
        $this->assertSame('failed', $stuck->fresh()->status);
        $this->assertSame('sms.error.unknownOutcome', $stuck->fresh()->error_message);
        $this->assertSame('pending', $inFlight->fresh()->status);
    }
}

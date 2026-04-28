<?php

namespace Tests\Unit;

use App\Models\School;
use App\Models\SmsMessage;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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
        return $this->app->make(SmsGateway::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sunday_quiet_hours_skip_logs_skipped_no_gateway(): void
    {
        // Pin to a Sunday morning in Addis Ababa.
        Carbon::setTestNow('2026-04-19 09:00:00');  // Sunday
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'absent_alert', [
            'childName' => 'Liya', 'schoolName' => $s->name, 'schoolPhone' => $s->phone,
        ]);

        $this->assertFalse($r['ok']);
        $this->assertSame('skipped', SmsMessage::where('id', $r['id'])->value('status'));
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'quiet hours must short-circuit before any gateway call');
    }

    public function test_billing_gate_inactive_logs_failed_and_blocks_gateway(): void
    {
        // Wednesday 08:00 Addis Ababa = 05:00 UTC. Avoids both Sunday and
        // the noon-cutoff for the 'absent' template — the only quiet-rule
        // checks ahead of the billing gate. We want the billing gate to
        // be the rejecter under test.
        Carbon::setTestNow('2026-04-15 05:00:00');
        $s = $this->school([
            'plan' => 'trial',
            'trial_ends_at' => now()->subDay(),  // expired
        ]);

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'absent_alert', [
            'childName' => 'Liya', 'schoolName' => $s->name, 'schoolPhone' => $s->phone,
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
        Carbon::setTestNow('2026-04-15 05:00:00');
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

    public function test_after_hours_send_is_skipped_with_window_reason(): void
    {
        // 19:00 UTC = 22:00 Addis Ababa, well past the 17:30 cutoff.
        // Wednesday so Sunday rule isn't the one that fires — we want
        // the time-window rule under test.
        Carbon::setTestNow('2026-04-15 19:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'absent_alert', [
            'childName' => 'Liya', 'schoolName' => $s->name, 'schoolPhone' => $s->phone,
        ]);

        $this->assertFalse($r['ok']);
        $this->assertSame('skipped', SmsMessage::where('id', $r['id'])->value('status'));
        $this->assertStringContainsString('17:30', SmsMessage::where('id', $r['id'])->value('error_message'));
        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'after-hours window must short-circuit before the gateway');
    }

    public function test_before_window_send_is_skipped(): void
    {
        // 02:00 UTC = 05:00 Addis Ababa, before the 06:00 start.
        Carbon::setTestNow('2026-04-15 02:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'absent_alert', [
            'childName' => 'Liya', 'schoolName' => $s->name, 'schoolPhone' => $s->phone,
        ]);

        $this->assertFalse($r['ok']);
        $this->assertSame('skipped', SmsMessage::where('id', $r['id'])->value('status'));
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

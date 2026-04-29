<?php

namespace Tests\Unit;

use App\Models\School;
use App\Models\SmsMessage;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\FakeSmsGateway;
use Tests\TestCase;

/**
 * Coverage for evening-push: grade and teacher-note SMS are held
 * until the configured evening hour (default 17:00 Addis) so the
 * parent reads them when the student is home and can have the
 * conversation right then ("you got 4/10 on math — let's talk")
 * or act on the reminder ("homework is due tomorrow — pack it").
 *
 * The behaviour matrix this file pins down:
 *
 *   compose at 11:00 → defer to TODAY 17:00
 *   compose at 18:00 → fire immediately (in window, past evening)
 *   compose at 22:00 → defer to TOMORROW 17:00 (skip Sunday)
 *   absent_alert at 11:00 → fires immediately (NOT in evening-push)
 *   announce at 11:00 → fires immediately (NOT in evening-push)
 *
 * Counts as an SMS-billing path under the subscription-tests rule —
 * grade and note types both pass through the billing gate normally.
 */
class EveningPushTest extends TestCase
{
    use RefreshDatabase;

    private function school(): School
    {
        return School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Sch',
            'phone' => '0911000111',
            'license_number' => 'L',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);
    }

    private function svc(): SmsService
    {
        return $this->app->make(SmsService::class);
    }

    private function gateway(): FakeSmsGateway
    {
        $g = $this->app->make(SmsGateway::class);
        Assert::assertInstanceOf(FakeSmsGateway::class, $g);

        return $g;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_grade_at_morning_defers_to_today_17_00(): void
    {
        // Wednesday 08:00 Addis = 05:00 UTC. In window (06:00–21:00),
        // before evening-push hour (17:00). grade_result should defer.
        Carbon::setTestNow('2026-04-15 05:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok'], 'grade defer must succeed (ok=true), not fail');
        $this->assertTrue($r['deferred'] ?? false);
        $this->assertSame('scheduled', SmsMessage::where('id', $r['id'])->value('status'));

        $scheduledFor = SmsMessage::where('id', $r['id'])->value('scheduled_for');
        $this->assertNotNull($scheduledFor);
        // Stored as UTC (Eloquent default); 17:00 Addis == 14:00 UTC.
        $when = CarbonImmutable::parse($scheduledFor)->setTimezone('Africa/Addis_Ababa');
        $this->assertSame('17:00', $when->format('H:i'));
        $this->assertSame('2026-04-15', $when->toDateString(),
            'morning compose must defer to TODAY 17:00, not tomorrow');

        $this->assertSame(0, $this->gateway()->countOfKind('send'),
            'evening-push must not call the gateway in the request thread');
    }

    public function test_grade_after_evening_push_hour_fires_immediately(): void
    {
        // Wednesday 18:00 Addis = 15:00 UTC. Past evening-push hour
        // (17:00) but still in the daily window (06:00–21:00). grade
        // should fire immediately, not defer.
        Carbon::setTestNow('2026-04-15 15:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok']);
        $this->assertFalse($r['deferred'] ?? false,
            'past 17:00 in-window the SMS must fire, not defer');
        $this->assertSame('sent', SmsMessage::where('id', $r['id'])->value('status'));
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
    }

    public function test_grade_after_window_defers_to_next_day_17_00(): void
    {
        // Wednesday 22:00 Addis = 19:00 UTC. Past 21:00 close. grade
        // type defers to NEXT 17:00 (Thursday) — not next 06:00 — so
        // the family-together intent survives the day boundary.
        Carbon::setTestNow('2026-04-15 19:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok']);
        $this->assertTrue($r['deferred'] ?? false);

        $scheduledFor = SmsMessage::where('id', $r['id'])->value('scheduled_for');
        $when = CarbonImmutable::parse($scheduledFor)->setTimezone('Africa/Addis_Ababa');
        $this->assertSame('17:00', $when->format('H:i'),
            'late-night grade must defer to next 17:00, not next 06:00');
        $this->assertSame('2026-04-16', $when->toDateString(),
            'next 17:00 is the Thursday following');
    }

    public function test_grade_saturday_late_skips_sunday_to_monday_17_00(): void
    {
        // Saturday 22:00 Addis = 19:00 UTC on a Saturday. After-hours,
        // and the next 17:00 (Sunday) must be skipped because Sunday
        // is the rest day. Defer target is Monday 17:00.
        Carbon::setTestNow('2026-04-18 19:00:00'); // Saturday 22:00 Addis
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'grade_result', [
            'childName' => 'Liya', 'subject' => 'Math', 'score' => 80, 'maxScore' => 100,
            'classAvgSuffix' => '', 'termSuffix' => '', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok']);
        $when = CarbonImmutable::parse(SmsMessage::where('id', $r['id'])->value('scheduled_for'))
            ->setTimezone('Africa/Addis_Ababa');
        $this->assertSame('Monday', $when->format('l'));
        $this->assertSame('17:00', $when->format('H:i'));
    }

    public function test_absent_alert_at_morning_fires_immediately(): void
    {
        // Wednesday 08:00 Addis = 05:00 UTC. absent_alert is morning-
        // urgent (NOT in EVENING_PUSH_TYPES) — parent must learn at 08:00
        // that the kid skipped at 08:00, not at 17:00 by which point
        // they've already missed half the school day. Existing behaviour
        // must be unaffected by the evening-push addition.
        Carbon::setTestNow('2026-04-15 05:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'absent_alert', [
            'childName' => 'Liya', 'schoolName' => $s->name, 'schoolPhone' => $s->phone,
        ]);

        $this->assertTrue($r['ok']);
        $this->assertFalse($r['deferred'] ?? false);
        $this->assertSame('sent', SmsMessage::where('id', $r['id'])->value('status'));
        $this->assertSame(1, $this->gateway()->countOfKind('send'));
    }

    public function test_announcement_at_morning_fires_immediately(): void
    {
        // announce types are broadcasts ("school closed Friday") — time
        // of day doesn't add value, so they're explicitly NOT in
        // EVENING_PUSH_TYPES. Verify they fire at 08:00, no deferral.
        Carbon::setTestNow('2026-04-15 05:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'announce_general', [
            'title' => 'Reminder', 'body' => 'PTA on Friday', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok']);
        $this->assertFalse($r['deferred'] ?? false);
        $this->assertSame('sent', SmsMessage::where('id', $r['id'])->value('status'));
    }

    public function test_window_extension_to_21_allows_evening_send(): void
    {
        // 20:00 Addis = 17:00 UTC. Used to be past the 17:30 close;
        // under the new 06:00–21:00 window, an announcement composed
        // at 20:00 fires immediately rather than deferring to tomorrow.
        Carbon::setTestNow('2026-04-15 17:00:00');
        $s = $this->school();

        $r = $this->svc()->send($s->id, 'Parent', '0911000222', 'announce_general', [
            'title' => 'Note', 'body' => 'PTA tomorrow', 'schoolName' => $s->name,
        ]);

        $this->assertTrue($r['ok']);
        $this->assertFalse($r['deferred'] ?? false,
            '20:00 Addis is now in window — must not defer');
        $this->assertSame('sent', SmsMessage::where('id', $r['id'])->value('status'));
    }

    public function test_preview_outcome_is_defer_evening_for_grade_in_morning(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00'); // 08:00 Addis Wed

        $this->assertSame('defer-evening', SmsService::previewOutcome('grade'));
        $this->assertSame('defer-evening', SmsService::previewOutcome('note'));
        // Non-evening-push types unchanged.
        $this->assertSame('send', SmsService::previewOutcome('announce'));
        $this->assertSame('send', SmsService::previewOutcome('absent'));
    }

    public function test_grade_bulk_at_morning_schedules_every_row_for_today_17_00(): void
    {
        // 5 grade_result sends through sendPerRecipient at 08:00 Addis.
        // Each row goes status='scheduled' with scheduled_for=today 17:00.
        // The deliver-scheduled-sms worker drains them in evening.
        Carbon::setTestNow('2026-04-15 05:00:00');
        $s = $this->school();

        $recipients = [];
        for ($i = 0; $i < 5; $i++) {
            $recipients[] = [
                'name' => "Parent {$i}",
                'phone' => '091100020'.$i,
                'language' => 'am',
                'vars' => [
                    'childName' => "Kid {$i}", 'subject' => 'Math',
                    'score' => 80, 'maxScore' => 100,
                    'classAvgSuffix' => '', 'termSuffix' => '',
                ],
            ];
        }

        $r = $this->svc()->sendPerRecipient($s->id, $recipients, 'grade_result', [
            'schoolName' => $s->name,
        ]);

        $this->assertSame(5, $r['succeeded'],
            'every recipient must be soft-delivered (scheduled rows count as succeeded)');
        $this->assertSame(0, $this->gateway()->countOfKind('bulkSendPersonalized'),
            'in-window evening-push must not call the bulk gateway endpoint at compose time');
        $this->assertSame(5, SmsMessage::where('school_id', $s->id)->where('status', 'scheduled')->count());

        $row = SmsMessage::where('school_id', $s->id)->where('status', 'scheduled')->first();
        $when = CarbonImmutable::parse($row->scheduled_for)->setTimezone('Africa/Addis_Ababa');
        $this->assertSame('17:00', $when->format('H:i'));
        $this->assertSame('2026-04-15', $when->toDateString());
    }
}

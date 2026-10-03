<?php

namespace Tests\Unit;

use App\Models\School;
use App\Services\BillingGate;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * BillingGate is the gate every SMS goes through. Wrong here means we
 * either:
 *   - charge a school that should be blocked (revenue + trust)
 *   - block a school that should be active (downtime)
 *
 * Each branch of status() gets a test. Time is frozen with setTestNow
 * so monthly/daily windows are deterministic.
 */
class BillingGateTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeSchool(array $attrs = []): School
    {
        return School::create(array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'Sch',
            'phone' => '0911000000',
            'license_number' => 'L',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ], $attrs));
    }

    private function logSms(School $school, int $count, string $status = 'sent', ?Carbon $at = null): void
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'school_id' => $school->id,
                'recipient_name' => 'P',
                'recipient_phone' => '0911000111',
                'body' => 'b',
                'type' => 'absent',
                'status' => $status,
                'created_at' => $at ?? now(),
            ];
        }
        DB::table('sms_messages')->insert($rows);
    }

    public function test_missing_school_returns_inactive(): void
    {
        $r = BillingGate::status('does-not-exist');
        $this->assertFalse($r['active']);
        $this->assertSame(BillingGate::STATE_MISSING, $r['state']);
    }

    public function test_trial_active_when_under_cap_and_in_window(): void
    {
        $s = $this->makeSchool(['plan' => 'trial', 'trial_ends_at' => now()->addDays(7)]);
        $this->logSms($s, 5, 'sent');

        $r = BillingGate::status($s->id);
        $this->assertTrue($r['active']);
        $this->assertSame(BillingGate::STATE_TRIAL_ACTIVE, $r['state']);
        $this->assertSame(5, $r['smsUsed']);
        $this->assertSame(BillingGate::TRIAL_SEGMENT_CAP, $r['smsCap']);
    }

    public function test_trial_blocked_when_sms_cap_hit(): void
    {
        $s = $this->makeSchool(['plan' => 'trial', 'trial_ends_at' => now()->addDays(7)]);
        $this->logSms($s, BillingGate::TRIAL_SEGMENT_CAP, 'sent');

        $r = BillingGate::status($s->id);
        $this->assertFalse($r['active'], 'trial should block once SMS cap is reached');
        $this->assertSame(BillingGate::STATE_TRIAL_EXPIRED, $r['state']);
    }

    public function test_trial_blocked_when_window_expired(): void
    {
        $s = $this->makeSchool(['plan' => 'trial', 'trial_ends_at' => now()->subDay()]);
        $r = BillingGate::status($s->id);
        $this->assertFalse($r['active']);
        $this->assertSame(BillingGate::STATE_TRIAL_EXPIRED, $r['state']);
    }

    public function test_paid_active_with_room_left(): void
    {
        Carbon::setTestNow('2026-04-15 10:00:00');
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->addDays(20),
        ]);
        $this->logSms($s, 100, 'sent', now());

        $r = BillingGate::status($s->id);
        $this->assertTrue($r['active']);
        $this->assertSame(BillingGate::STATE_PAID_ACTIVE, $r['state']);
        $this->assertSame(100, $r['monthlyUsed']);
        $this->assertSame(100, $r['dailyUsed']);
        $this->assertSame(BillingGate::MONTHLY_SEGMENT_CAP - 100, $r['monthlyRemaining']);
    }

    public function test_daily_and_monthly_windows_start_at_addis_midnight(): void
    {
        // 2026-05-01 01:00 Addis = 2026-04-30 22:00 UTC. A send at 00:30
        // Addis (21:30 UTC the day before) is today's and this month's;
        // one at 23:30 Addis on 30 April (20:30 UTC) is neither.
        Carbon::setTestNow(Carbon::parse('2026-04-30 22:00:00', 'UTC'));
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->addDays(20),
        ]);
        $this->logSms($s, 3, 'sent', Carbon::parse('2026-04-30 21:30:00', 'UTC'));
        $this->logSms($s, 5, 'sent', Carbon::parse('2026-04-30 20:30:00', 'UTC'));

        $r = BillingGate::status($s->id);
        $this->assertSame(3, $r['dailyUsed']);
        $this->assertSame(3, $r['monthlyUsed']);
    }

    public function test_paid_topup_extends_effective_remaining(): void
    {
        Carbon::setTestNow('2026-04-15 10:00:00');
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->addDays(20),
            // Deliberately larger than the daily ceiling so the daily
            // ceiling is what binds below. When this balance was equal to
            // the daily cap the assertion passed either way and stopped
            // testing anything.
            'sms_topup_balance' => BillingGate::DAILY_SEGMENT_CAP + 1000,
        ]);
        // Burn the entire monthly bucket on PREVIOUS days so the daily
        // cap doesn't double-bind. The topup is what should keep the
        // school alive today — monthly is exhausted but daily is fresh.
        $this->logSms($s, BillingGate::MONTHLY_SEGMENT_CAP, 'sent', now()->subDays(5));

        $r = BillingGate::status($s->id);
        $this->assertTrue($r['active'], 'topup should keep school active past monthly cap');
        $this->assertSame(0, $r['monthlyRemaining']);
        $this->assertSame(BillingGate::DAILY_SEGMENT_CAP + 1000, $r['topupBalance']);
        // Daily ceiling binds: min(daily, 0 + topup) where topup > daily.
        $this->assertSame(BillingGate::DAILY_SEGMENT_CAP, $r['effectiveRemaining']);
    }

    public function test_paid_daily_cap_exhausted_blocks_even_with_topup(): void
    {
        Carbon::setTestNow('2026-04-15 14:00:00');
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->addDays(20),
            'sms_topup_balance' => 5000,
        ]);
        // Burn the daily cap today.
        $this->logSms($s, BillingGate::DAILY_SEGMENT_CAP, 'sent', now()->copy()->setTimezone('Africa/Addis_Ababa')->startOfDay()->addHours(8));

        $r = BillingGate::status($s->id);
        $this->assertFalse($r['active'], 'daily cap is a hard ceiling — topup cannot bypass it');
        $this->assertSame(BillingGate::STATE_PAID_MONTHLY_EXHAUSTED, $r['state']);
        $this->assertSame(0, $r['effectiveRemaining']);
    }

    public function test_paid_grace_period_remains_active_with_warning(): void
    {
        Carbon::setTestNow('2026-04-15 10:00:00');
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            // Period ended 6 hours ago — inside the GRACE_DAYS=1 window.
            'current_period_end' => now()->subHours(6),
        ]);
        $r = BillingGate::status($s->id);
        $this->assertTrue($r['active'], 'school inside grace window keeps service');
        $this->assertSame(BillingGate::STATE_PAID_GRACE, $r['state']);
        $this->assertTrue($r['inGracePeriod']);
    }

    public function test_paid_past_grace_blocked(): void
    {
        Carbon::setTestNow('2026-04-15 10:00:00');
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            // Past grace (1 day + 1 hour expired).
            'current_period_end' => now()->subHours(25),
        ]);
        $r = BillingGate::status($s->id);
        $this->assertFalse($r['active']);
        $this->assertSame(BillingGate::STATE_PAID_EXPIRED, $r['state']);
    }

    public function test_suspended_school_overrides_everything(): void
    {
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->addDays(30),
            'sms_topup_balance' => 999_999,
            'suspended_at' => now()->subHour(),
            'suspended_reason' => 'KYC fraud signals',
        ]);
        $r = BillingGate::status($s->id);
        $this->assertFalse($r['active'], 'suspension is the highest-priority gate');
        $this->assertSame(BillingGate::STATE_SUSPENDED, $r['state']);
        $this->assertStringContainsString('KYC fraud', $r['reason']);
    }

    public function test_only_billable_statuses_count_toward_caps(): void
    {
        $s = $this->makeSchool(['plan' => 'trial', 'trial_ends_at' => now()->addDays(7)]);
        // Mix of statuses — only sent/delivered count.
        $this->logSms($s, 50, 'sent');
        $this->logSms($s, 50, 'delivered');
        $this->logSms($s, 1000, 'failed');     // doesn't bill
        $this->logSms($s, 1000, 'skipped');    // doesn't bill
        $this->logSms($s, 1000, 'pending');    // doesn't bill

        $r = BillingGate::status($s->id);
        $this->assertSame(100, $r['smsUsed'], 'only sent + delivered should count');
    }

    public function test_grace_period_keeps_the_daily_cap(): void
    {
        // Expired an hour ago, still in grace, already at today's cap:
        // grace must not hand out a day of unlimited sends.
        Carbon::setTestNow('2026-04-15 10:00:00');
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->subHour(),
        ]);
        $this->logSms($s, BillingGate::DAILY_SEGMENT_CAP, 'sent', now());

        $r = BillingGate::status($s->id);
        $this->assertFalse($r['active']);
        $this->assertTrue($r['inGracePeriod']);
        $this->assertSame(BillingGate::STATE_PAID_MONTHLY_EXHAUSTED, $r['state']);
    }

    public function test_grace_period_with_room_left_still_sends(): void
    {
        Carbon::setTestNow('2026-04-15 10:00:00');
        $s = $this->makeSchool([
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->subHour(),
        ]);

        $r = BillingGate::status($s->id);
        $this->assertTrue($r['active']);
        $this->assertSame(BillingGate::STATE_PAID_GRACE, $r['state']);
    }

    public function test_the_platform_account_is_never_capped(): void
    {
        // The platform row is on a trial plan in production; its own sends
        // (signup alerts, reminders, admin resets) must not hit the
        // 400-segment trial allowance.
        $p = $this->makeSchool(['id' => 'platform-admin', 'plan' => 'trial']);
        $this->logSms($p, BillingGate::TRIAL_SEGMENT_CAP + 50, 'sent', now());

        $r = BillingGate::status('platform-admin');
        $this->assertTrue($r['active']);
        $this->assertSame(BillingGate::STATE_PLATFORM, $r['state']);
    }
}

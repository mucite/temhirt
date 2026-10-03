<?php

namespace App\Services;

use App\Models\School;
use App\Models\SmsMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Billing gate — the single function that decides whether a school is
 * allowed to send SMS / use paid features right now.
 *
 * Used by:
 *   - SmsService (block sends when inactive)
 *   - Billing page (display state)
 *
 * Same shape as the Next.js getPlanStatus().
 */
final class BillingGate
{
    public const STATE_TRIAL_ACTIVE = 'trial_active';

    public const STATE_TRIAL_EXPIRED = 'trial_expired';

    public const STATE_PAID_ACTIVE = 'paid_active';

    public const STATE_PAID_MONTHLY_EXHAUSTED = 'paid_monthly_exhausted';

    public const STATE_PAID_GRACE = 'paid_grace';

    public const STATE_PAID_EXPIRED = 'paid_expired';

    public const STATE_SUSPENDED = 'suspended';

    public const STATE_MISSING = 'missing';

    /** The platform's own sends (admin alerts, billing reminders, admin resets). */
    public const STATE_PLATFORM = 'platform';

    /**
     * Trial segment allowance. Schools in trial can send at most this
     * many billed segments before they have to verify + subscribe.
     *
     * Every trial is unrecovered spend, so this is the per-signup
     * exposure, and it is denominated in segments because segments are
     * what the SMS gateway invoices:
     *
     *   400 segments × 0.39675 ETB = 158.70 ETB per signup
     *
     * At the ~2 segments a normal Amharic template costs, that is about
     * MESSAGE_ALLOWANCE_DIVISOR-worth of messages — roughly 200 — which
     * covers the story the marketing copy promises: one grade run for a
     * week (an attendance week, one class announcement, one grade round,
     * a few parent notes). A school that spends it on twelve-segment
     * announcements instead gets fewer messages, which is correct: the
     * cost to us is the same either way.
     *
     * Public copy quotes the message-equivalent via trialMessageAllowance()
     * and the `:cap` placeholder — see lang/*.json. Don't hardcode it.
     */
    public const TRIAL_SEGMENT_CAP = 400;

    /**
     * Monthly segment allowance for paid (non-trial) plans.
     *
     * This constant is the margin control, not a usage guess: the plan is
     * one flat quarterly fee, so the allowance is the only thing standing
     * between the price and an unbounded gateway bill. It is therefore
     * derived from the price and a target gross margin.
     *
     *   plan price                     19,900 ETB / quarter
     *   ÷ 3                          =  6,633 ETB / month of revenue
     *   allowed SMS cost at 50% GM   =  3,317 ETB / month
     *   ÷ 0.39675 ETB per segment    =  8,360 segments
     *
     * 8,000 holds ~52% gross margin for a school that empties the bucket
     * every month — and unlike a message cap, that is a guarantee rather
     * than an assumption about how long the messages are. The typical
     * month measured across every send site (20 attendance days, two
     * announcements, one grade round, fee reminders) is ~7,000 segments,
     * leaving ~58%. The plan works out to 8.29 ETB per student per month
     * at STUDENT_CAP.
     *
     * Counting rows here instead of segments was a real hole: an
     * announcement composed at the validator's ceiling is twelve segments,
     * so 4,000 such messages would have passed a 4,000-message cap while
     * billing 19,044 ETB against 6,633 of revenue. One school-wide
     * maximum-length announcement cost 3,808 ETB from a single click and
     * consumed 20% of the old cap.
     *
     * Schools that legitimately send more buy a top-up bundle, which
     * carries its own ~55% margin — that's the upsell path, not a
     * punishment, and it is what keeps heavy users from being priced on
     * the same flat fee as light ones.
     *
     * If you change the price, change this with it. The two are one
     * decision; public copy quotes the message-equivalent via
     * monthlyMessageAllowance() and the `:monthly` placeholder.
     *
     * Per *calendar* month. Resets at 00:00 on the 1st in
     * Africa/Addis_Ababa (matches school-billing-cycle convention).
     */
    public const MONTHLY_SEGMENT_CAP = 8000;

    /**
     * Daily segment ceiling for paid plans — anti-runaway guard. The
     * monthly average works out to ~360 segments/day (8000/22 school
     * days), but real usage is bursty: most days are quiet (just
     * attendance, ~100 segments) and announcement days spike to 1,600 in
     * a single click. A flat-average daily ceiling would refuse every
     * broadcast.
     *
     * 2,000 = one full short broadcast (800 parents × 2 segments) + a
     * typical attendance day (~40 absent × 2) + headroom for a grade
     * burst or fee reminders. Stops a runaway day (somebody sending the
     * same announcement four times by mistake) from eating a quarter of
     * the monthly bucket before support notices — and now also stops a
     * single very long announcement, which the old message-based ceiling
     * waved straight through.
     *
     * Unlike the monthly cap, top-ups DO NOT extend this. The daily cap
     * is a hard ceiling per calendar day in Africa/Addis_Ababa — its
     * job is to bound damage, not to be a paywall.
     */
    public const DAILY_SEGMENT_CAP = 2000;

    /**
     * Grace period after a paid plan's `current_period_end` during which
     * the school is still functional but visibly warned. Lets a school
     * pay tomorrow morning without parents missing today's absence SMS.
     * After this window, service is blocked until they pay again.
     */
    public const GRACE_DAYS = 1;

    /**
     * "Expiring soon" window — schools whose `current_period_end` falls
     * inside this many hours from now get the 1-day-left SMS reminder.
     */
    public const EXPIRING_SOON_HOURS = 36;

    /**
     * Allowances expressed in whole messages, for anything a school
     * reads.
     *
     * The gates budget segments because that is what we are billed, but
     * "segment" is a telecoms term no principal should have to learn.
     * Public copy, the pricing page and the legal terms therefore quote
     * the message-equivalent: the segment allowance divided by what a
     * normal template costs (services.sms.avg_segments, 2 for Amharic).
     *
     * The number is honest for ordinary use and deliberately conservative
     * for abuse — a school sending twelve-segment announcements gets
     * fewer messages than advertised, which is the correct behaviour and
     * why the copy says "up to".
     */
    public static function monthlyMessageAllowance(): int
    {
        return self::asMessages(self::MONTHLY_SEGMENT_CAP);
    }

    public static function dailyMessageAllowance(): int
    {
        return self::asMessages(self::DAILY_SEGMENT_CAP);
    }

    public static function trialMessageAllowance(): int
    {
        return self::asMessages(self::TRIAL_SEGMENT_CAP);
    }

    /**
     * Convert any segment figure to the message-equivalent a school
     * should see — top-up bundle sizes, remaining balances, allowances.
     */
    public static function segmentsToMessages(int $segments): int
    {
        return self::asMessages($segments);
    }

    private static function asMessages(int $segments): int
    {
        $per = max(1.0, (float) config('services.sms.avg_segments', 2));

        return (int) floor($segments / $per);
    }

    /**
     * Per-process memo of status() results, keyed by school_id. Avoids
     * recomputing the school lookup + monthly aggregate when the same
     * request (or queue-job invocation) calls status() multiple times —
     * notably when SmsService::send() runs once per recipient inside a
     * loop. Cleared between jobs by flush(); see SendPerRecipientSms.
     *
     * @var array<string, array<string,mixed>>
     */
    private static array $statusMemo = [];

    /**
     * Clear the per-process memo. Queue jobs that loop send() should call
     * this at the start of handle() so a long-lived worker doesn't serve
     * stale plan state across jobs (e.g. the school just topped up between
     * job 1 and job 2).
     */
    public static function flush(): void
    {
        self::$statusMemo = [];
    }

    /** Store and return — used by every status() return to populate the memo. */
    private static function memo(string $schoolId, array $result): array
    {
        return self::$statusMemo[$schoolId] = $result;
    }

    /**
     * The six common keys are always present. The rest depend on which
     * branch the school falls into: trial schools carry the trial
     * allowance pair, paid schools carry the monthly/daily buckets, and
     * every paid shape carries `inGracePeriod`.
     *
     * Declaring the optional keys rather than only the common six is what
     * lets callers read them without a phpstan baseline entry per call
     * site — the previous six-key shape was simply wrong about what this
     * method returns.
     *
     * @return array{
     *   active:bool, state:string, plan:string,
     *   expiresAt:?\DateTimeInterface, daysLeft:int, reason:?string,
     *   smsUsed?:int, smsCap?:int,
     *   monthlyUsed?:int, monthlyCap?:int, monthlyRemaining?:int,
     *   dailyUsed?:int, dailyCap?:int, dailyRemaining?:int,
     *   topupBalance?:int, effectiveRemaining?:int,
     *   inGracePeriod?:bool
     * }
     */
    public static function status(string $schoolId): array
    {
        if (isset(self::$statusMemo[$schoolId])) {
            return self::$statusMemo[$schoolId];
        }

        // The platform account isn't a customer: its sends are operational
        // (new-signup alerts, billing reminders, admin password resets) and
        // the platform pays for them. Its row sits on a trial plan, so it
        // was capped at the 400-segment trial allowance and every platform
        // SMS would have started failing after a couple of hundred sends.
        if ($schoolId === 'platform-admin') {
            return self::memo($schoolId, [
                'active' => true,
                'state' => self::STATE_PLATFORM,
                'plan' => 'platform',
                'expiresAt' => null,
                'daysLeft' => 0,
                'effectiveRemaining' => 1_000_000_000,
                'reason' => null,
            ]);
        }

        $school = School::find($schoolId);
        if (! $school) {
            return self::memo($schoolId, [
                'active' => false,
                'state' => self::STATE_MISSING,
                'plan' => 'trial',
                'expiresAt' => null,
                'daysLeft' => 0,
                'reason' => 'School not found',
            ]);
        }

        $now = now();

        // Highest-priority gate: platform-admin suspension. Overrides any
        // plan/cap state — a suspended school cannot send SMS no matter
        // what tier they're on or how many top-ups they have. Cleared by
        // the unsuspend admin action; admin_actions table holds the
        // append-only audit trail for both directions.
        if ($school->suspended_at !== null) {
            return self::memo($schoolId, [
                'active' => false,
                'state' => self::STATE_SUSPENDED,
                'plan' => $school->plan,
                'expiresAt' => null,
                'daysLeft' => 0,
                'reason' => $school->suspended_reason
                    ? 'Suspended by platform admin: '.$school->suspended_reason
                    : 'Suspended by platform admin.',
            ]);
        }

        if ($school->plan === 'trial') {
            $ends = $school->trial_ends_at;
            $expired = $ends !== null && $ends->lessThanOrEqualTo($now);

            // Trial allowance — sum the billed segments sent so far in
            // trial; if we're over, treat the trial as inactive even when
            // the date window is still open. Summing `segments` rather
            // than counting rows is what bounds the founder's exposure at
            // TRIAL_SEGMENT_CAP × the per-segment rate: a row is not a
            // fixed amount of money, a segment is.
            $smsUsed = (int) SmsMessage::where('school_id', $schoolId)
                ->whereIn('status', ['sent', 'delivered'])
                ->sum('segments');
            $smsExhausted = $smsUsed >= self::TRIAL_SEGMENT_CAP;

            $blocked = $expired || $smsExhausted;

            return self::memo($schoolId, [
                'active' => ! $blocked,
                'state' => $blocked ? self::STATE_TRIAL_EXPIRED : self::STATE_TRIAL_ACTIVE,
                'plan' => 'trial',
                'expiresAt' => $ends,
                'daysLeft' => $ends ? max(0, (int) ceil($now->diffInSeconds($ends, false) / 86400)) : 0,
                'smsUsed' => $smsUsed,
                'smsCap' => self::TRIAL_SEGMENT_CAP,
                'reason' => $smsExhausted
                    ? 'Trial SMS limit reached. Activate a plan to keep sending.'
                    : ($expired ? 'Trial has ended. Activate a plan to keep sending SMS.' : null),
            ]);
        }

        // Paid plan — three sub-states:
        //   - period_end in future            → paid_active (full access)
        //   - period_end past, within grace   → paid_grace (active but warned)
        //   - period_end past + grace expired → paid_expired (blocked)
        // A re-payment via Chapa pushes period_end forward; the next
        // call here returns paid_active again with no extra plumbing.
        $ends = $school->current_period_end;
        if ($ends === null) {
            return self::memo($schoolId, [
                'active' => false,
                'state' => self::STATE_PAID_EXPIRED,
                'plan' => $school->plan,
                'expiresAt' => null,
                'daysLeft' => 0,
                'inGracePeriod' => false,
                'reason' => 'Subscription has ended. Renew to keep sending SMS.',
            ]);
        }

        if ($ends->isFuture()) {
            $usage = self::usageBuckets($schoolId, $school, $now);
            $exhausted = $usage['effectiveRemaining'] === 0;

            return self::memo($schoolId, [
                'active' => ! $exhausted,
                'state' => $exhausted
                    ? self::STATE_PAID_MONTHLY_EXHAUSTED
                    : self::STATE_PAID_ACTIVE,
                'plan' => $school->plan,
                'expiresAt' => $ends,
                'daysLeft' => max(0, (int) ceil($now->diffInSeconds($ends, false) / 86400)),
                'inGracePeriod' => false,
                'reason' => $usage['capReason'],
            ] + $usage);
        }

        // Past expiry — within grace? Service continues for the grace day,
        // but under the same daily/monthly limits: grace used to skip them,
        // so a school already at its cap got a day of unlimited sends.
        $graceEnd = $ends->copy()->addDays(self::GRACE_DAYS);
        if ($graceEnd->isFuture()) {
            $usage = self::usageBuckets($schoolId, $school, $now);
            $exhausted = $usage['effectiveRemaining'] === 0;

            return self::memo($schoolId, [
                'active' => ! $exhausted,
                // Exhausted reads as the cap state so deliverDue defers
                // rather than fails — renewing or a new day reopens it.
                'state' => $exhausted ? self::STATE_PAID_MONTHLY_EXHAUSTED : self::STATE_PAID_GRACE,
                'plan' => $school->plan,
                'expiresAt' => $ends,
                'graceEndsAt' => $graceEnd,
                'daysLeft' => 0,
                'inGracePeriod' => true,
                'reason' => $usage['capReason'] ?? 'Grace period — pay today to avoid service interruption.',
            ] + $usage);
        }

        // Past grace → blocked.
        return self::memo($schoolId, [
            'active' => false,
            'state' => self::STATE_PAID_EXPIRED,
            'plan' => $school->plan,
            'expiresAt' => $ends,
            'daysLeft' => 0,
            'inGracePeriod' => false,
            'reason' => 'Subscription has ended. Renew to keep sending SMS.',
        ]);
    }

    /**
     * Daily + monthly segment usage against the paid caps, with the
     * top-up balance. Monthly is the current calendar month in Addis, so
     * it lines up with how a principal thinks ("this month I sent…").
     * Counts only billable sends (sent + delivered).
     *
     * @return array{monthlyUsed:int, monthlyCap:int, monthlyRemaining:int, dailyUsed:int, dailyCap:int, dailyRemaining:int, topupBalance:int, effectiveRemaining:int, capReason:?string}
     */
    private static function usageBuckets(string $schoolId, School $school, CarbonInterface $now): array
    {
        // Boundaries are Addis midnights, converted back to UTC before
        // binding: created_at is stored in UTC and the query builder
        // formats a Carbon without converting its timezone.
        $localNow = $now->copy()->setTimezone('Africa/Addis_Ababa');
        $monthStart = $localNow->copy()->startOfMonth()->utc();
        $dayStart = $localNow->copy()->startOfDay()->utc();

        // One aggregate query for both windows, summing billed segments
        // rather than counting rows — see MONTHLY_SEGMENT_CAP. Uses the
        // (school_id, status, created_at) index.
        $counts = DB::table('sms_messages')
            ->where('school_id', $schoolId)
            ->whereIn('status', ['sent', 'delivered'])
            ->where('created_at', '>=', $monthStart)
            ->selectRaw(
                'SUM(segments) AS monthly_used, '.
                'SUM(CASE WHEN created_at >= ? THEN segments ELSE 0 END) AS daily_used',
                [$dayStart]
            )
            ->first();
        $monthlyUsed = (int) ($counts->monthly_used ?? 0);
        $dailyUsed = (int) ($counts->daily_used ?? 0);

        $monthlyRemaining = max(0, self::MONTHLY_SEGMENT_CAP - $monthlyUsed);
        $dailyRemaining = max(0, self::DAILY_SEGMENT_CAP - $dailyUsed);
        $topupBalance = (int) ($school->sms_topup_balance ?? 0);

        // Top-ups can save a stretched month; they cannot break a runaway
        // day, so the daily ceiling always bounds the total.
        $effectiveRemaining = min($dailyRemaining, $monthlyRemaining + $topupBalance);
        $capReason = null;
        if ($effectiveRemaining === 0) {
            $capReason = $dailyRemaining === 0 && ($monthlyRemaining + $topupBalance) > 0
                ? 'Daily SMS limit reached. Sending resumes tomorrow morning.'
                : 'Monthly SMS limit reached and no top-up balance left. Buy a top-up bundle to keep sending.';
        }

        return [
            'monthlyUsed' => $monthlyUsed,
            'monthlyCap' => self::MONTHLY_SEGMENT_CAP,
            'monthlyRemaining' => $monthlyRemaining,
            'dailyUsed' => $dailyUsed,
            'dailyCap' => self::DAILY_SEGMENT_CAP,
            'dailyRemaining' => $dailyRemaining,
            'topupBalance' => $topupBalance,
            'effectiveRemaining' => $effectiveRemaining,
            'capReason' => $capReason,
        ];
    }
}

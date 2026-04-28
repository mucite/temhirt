<?php

namespace App\Services;

use App\Models\School;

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
    public const STATE_TRIAL_ACTIVE             = 'trial_active';
    public const STATE_TRIAL_EXPIRED            = 'trial_expired';
    public const STATE_PAID_ACTIVE              = 'paid_active';
    public const STATE_PAID_MONTHLY_EXHAUSTED   = 'paid_monthly_exhausted';
    public const STATE_PAID_GRACE               = 'paid_grace';
    public const STATE_PAID_EXPIRED             = 'paid_expired';
    public const STATE_SUSPENDED                = 'suspended';
    public const STATE_MISSING                  = 'missing';

    /**
     * Trial SMS cap. Schools in trial can send at most this many SMS
     * before they have to verify + subscribe. Sized to be enough to feel
     * the product (a few attendance days, some grades, one announcement
     * to a class) but not enough to free-ride at the founder's expense.
     */
    public const TRIAL_SMS_CAP = 300;

    /**
     * Monthly SMS cap for paid (non-trial) plans. Sized to cover daily
     * attendance + grades + ~5 announcements/mo at any school size up to
     * STUDENT_CAP (800). Schools that legitimately send more buy a top-up
     * bundle — that's the upsell path, not a punishment.
     *
     * The cap is per *calendar* month. Resets at 00:00 on the 1st in
     * Africa/Addis_Ababa (matches school-billing-cycle convention).
     */
    public const MONTHLY_SMS_CAP = 5000;

    /**
     * Daily SMS cap for paid plans — anti-runaway guard. The monthly
     * average works out to ~227/day (5000/22 school days), but real
     * usage is bursty: most days are quiet (just attendance, ~50 SMS)
     * and announcement days spike to ~800 in a single click. A flat-
     * average daily cap would refuse every broadcast.
     *
     * 1,000 = one full broadcast (800 parents) + a typical attendance
     * day (~40 absent) + headroom for a grade burst or fee reminders.
     * Stops a runaway day (somebody sending the same announcement four
     * times by mistake) from eating 30% of the monthly bucket before
     * support notices.
     *
     * Unlike the monthly cap, top-ups DO NOT extend this. The daily cap
     * is a hard ceiling per calendar day in Africa/Addis_Ababa — its
     * job is to bound damage, not to be a paywall.
     */
    public const DAILY_SMS_CAP = 1000;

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
     * @return array{
     *   active:bool, state:string, plan:string,
     *   expiresAt:?\DateTimeInterface, daysLeft:int, reason:?string
     * }
     */
    public static function status(string $schoolId): array
    {
        if (isset(self::$statusMemo[$schoolId])) {
            return self::$statusMemo[$schoolId];
        }

        $school = School::find($schoolId);
        if (! $school) {
            return self::memo($schoolId, [
                'active'    => false,
                'state'     => self::STATE_MISSING,
                'plan'      => 'trial',
                'expiresAt' => null,
                'daysLeft'  => 0,
                'reason'    => 'School not found',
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
                'active'    => false,
                'state'     => self::STATE_SUSPENDED,
                'plan'      => $school->plan,
                'expiresAt' => null,
                'daysLeft'  => 0,
                'reason'    => $school->suspended_reason
                    ? 'Suspended by platform admin: '.$school->suspended_reason
                    : 'Suspended by platform admin.',
            ]);
        }

        if ($school->plan === 'trial') {
            $ends    = $school->trial_ends_at;
            $expired = $ends !== null && $ends->lessThanOrEqualTo($now);

            // Trial SMS cap — count successful sends so far in trial; if
            // we're over, treat the trial as inactive even when the date
            // window is still open. This bounds the founder's exposure
            // per signup at TRIAL_SMS_CAP × per-SMS rate.
            $smsUsed = \App\Models\SmsMessage::where('school_id', $schoolId)
                ->whereIn('status', ['sent', 'delivered'])
                ->count();
            $smsExhausted = $smsUsed >= self::TRIAL_SMS_CAP;

            $blocked = $expired || $smsExhausted;
            return self::memo($schoolId, [
                'active'    => ! $blocked,
                'state'     => $blocked ? self::STATE_TRIAL_EXPIRED : self::STATE_TRIAL_ACTIVE,
                'plan'      => 'trial',
                'expiresAt' => $ends,
                'daysLeft'  => $ends ? max(0, (int) ceil($now->diffInSeconds($ends, false) / 86400)) : 0,
                'smsUsed'   => $smsUsed,
                'smsCap'    => self::TRIAL_SMS_CAP,
                'reason'    => $smsExhausted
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
                'active'    => false,
                'state'     => self::STATE_PAID_EXPIRED,
                'plan'      => $school->plan,
                'expiresAt' => null,
                'daysLeft'  => 0,
                'inGracePeriod' => false,
                'reason'    => 'Subscription has ended. Renew to keep sending SMS.',
            ]);
        }

        if ($ends->isFuture()) {
            // Monthly SMS bucket — counted within the current calendar month
            // in Africa/Addis_Ababa so it lines up with how a principal
            // thinks ("this month I sent…"). Counts only billable sends
            // (sent + delivered); pending/failed/skipped don't bill so
            // they don't deplete the bucket.
            $localNow   = $now->copy()->setTimezone('Africa/Addis_Ababa');
            $monthStart = $localNow->copy()->startOfMonth();
            $dayStart   = $localNow->copy()->startOfDay();

            // One aggregate query for both windows. The previous version
            // pulled every monthly billable row into PHP and counted them
            // there — at MONTHLY_SMS_CAP (5,000), that meant materialising
            // up to 5K rows per gate check on every SMS send. SUM(IF(...))
            // pushes both counts into the SQL engine instead, which uses
            // the (school_id, status) index and never leaves the DB.
            $counts = \Illuminate\Support\Facades\DB::table('sms_messages')
                ->where('school_id', $schoolId)
                ->whereIn('status', ['sent', 'delivered'])
                ->where('created_at', '>=', $monthStart)
                ->selectRaw(
                    'COUNT(*) AS monthly_used, '.
                    'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS daily_used',
                    [$dayStart]
                )
                ->first();
            $monthlyUsed = (int) ($counts->monthly_used ?? 0);
            $dailyUsed   = (int) ($counts->daily_used   ?? 0);

            $monthlyRemaining = max(0, self::MONTHLY_SMS_CAP - $monthlyUsed);
            $dailyRemaining   = max(0, self::DAILY_SMS_CAP   - $dailyUsed);
            $topupBalance     = (int) ($school->sms_topup_balance ?? 0);

            // Effective remaining = (monthly bucket + top-up balance), but
            // never more than what's left in today's hard daily ceiling.
            // Top-ups can save a stretched month; they cannot break a
            // runaway day.
            $effectiveRemaining = min(
                $dailyRemaining,
                $monthlyRemaining + $topupBalance,
            );
            $exhausted = $effectiveRemaining === 0;
            $dailyExhausted = $dailyRemaining === 0;
            $monthlyAndTopupGone = ($monthlyRemaining + $topupBalance) === 0;

            return self::memo($schoolId, [
                'active'             => ! $exhausted,
                'state'              => $exhausted
                    ? self::STATE_PAID_MONTHLY_EXHAUSTED
                    : self::STATE_PAID_ACTIVE,
                'plan'               => $school->plan,
                'expiresAt'          => $ends,
                'daysLeft'           => max(0, (int) ceil($now->diffInSeconds($ends, false) / 86400)),
                'inGracePeriod'      => false,
                'monthlyUsed'        => $monthlyUsed,
                'monthlyCap'         => self::MONTHLY_SMS_CAP,
                'monthlyRemaining'   => $monthlyRemaining,
                'dailyUsed'          => $dailyUsed,
                'dailyCap'           => self::DAILY_SMS_CAP,
                'dailyRemaining'     => $dailyRemaining,
                'topupBalance'       => $topupBalance,
                'effectiveRemaining' => $effectiveRemaining,
                'reason'             => $exhausted
                    ? ($dailyExhausted && ! $monthlyAndTopupGone
                        ? 'Daily SMS limit reached. Sending resumes tomorrow morning.'
                        : 'Monthly SMS limit reached and no top-up balance left. Buy a top-up bundle to keep sending.')
                    : null,
            ]);
        }

        // Past expiry — within grace?
        $graceEnd = $ends->copy()->addDays(self::GRACE_DAYS);
        if ($graceEnd->isFuture()) {
            return self::memo($schoolId, [
                'active'    => true,   // service continues, but warned
                'state'     => self::STATE_PAID_GRACE,
                'plan'      => $school->plan,
                'expiresAt' => $ends,
                'graceEndsAt' => $graceEnd,
                'daysLeft'  => 0,
                'inGracePeriod' => true,
                'reason'    => 'Grace period — pay today to avoid service interruption.',
            ]);
        }

        // Past grace → blocked.
        return self::memo($schoolId, [
            'active'    => false,
            'state'     => self::STATE_PAID_EXPIRED,
            'plan'      => $school->plan,
            'expiresAt' => $ends,
            'daysLeft'  => 0,
            'inGracePeriod' => false,
            'reason'    => 'Subscription has ended. Renew to keep sending SMS.',
        ]);
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\SmsMessage;
use App\Models\Subscription;
use App\Services\BillingGate;
use App\Services\ChapaService;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Platform-operator dashboard. The single screen the founder lands on
 * after login: are we making money, what are we burning on trials, who
 * needs a call. Everything is computed across all schools (super-admin
 * has TenantContext disabled, so no scoping).
 */
class DashboardController extends Controller
{
    /**
     * Expected billed segments/month for one school at
     * App\Models\School::STUDENT_CAP, used by the break-even model. See
     * the derivation at the call site.
     */
    private const TYPICAL_MONTHLY_SEGMENTS_PER_SCHOOL = 7000;

    public function index(Request $request)
    {
        $now = now();
        // Months are Addis calendar months; query bounds convert back to
        // UTC because paid_at / created_at are stored in UTC.
        $startOfMonth = $now->copy()->setTimezone('Africa/Addis_Ababa')->startOfMonth()->utc();
        $startOfQuarter = $now->copy()->subDays(90);
        $graceCutoff = $now->copy()->subDays(BillingGate::GRACE_DAYS);

        // ── Schools breakdown ──────────────────────────────
        // We deliberately exclude the platform-admin school from counts.
        $schoolsQ = School::query()->where('id', '!=', 'platform-admin');

        $totalSchools = (clone $schoolsQ)->count();
        $trialSchools = (clone $schoolsQ)
            ->where('plan', 'trial')
            ->where(fn ($q) => $q->whereNull('trial_ends_at')->orWhere('trial_ends_at', '>', $now))
            ->count();
        $paidActive = (clone $schoolsQ)
            ->where('plan', '!=', 'trial')
            ->where('current_period_end', '>=', $graceCutoff)
            ->count();
        $pastGrace = (clone $schoolsQ)
            ->where('plan', '!=', 'trial')
            ->where('current_period_end', '<', $graceCutoff)
            ->count();
        $kycPending = (clone $schoolsQ)->where('kyc_status', 'pending')->count();

        // ── Sales ──────────────────────────────────────────
        // Revenue = paid subscriptions in window. Pre-VAT (what you keep
        // after remitting 15% VAT) so the number is "what's actually mine".
        // Split subscription revenue from top-up revenue so MRR (recurring)
        // vs one-time isn't muddled — top-ups are in 'topup_*' plan codes.
        $vat = 1 + ((float) config('services.sms.vat_pct', 15) / 100);

        $revenueQuarterGross = Subscription::where('status', 'paid')
            ->where('paid_at', '>=', $startOfQuarter)->sum('amount');
        $revenueMonthGross = Subscription::where('status', 'paid')
            ->where('paid_at', '>=', $startOfMonth)->sum('amount');

        $subRevenueMonthGross = Subscription::where('status', 'paid')
            ->where('plan', 'not like', 'topup%')
            ->where('paid_at', '>=', $startOfMonth)->sum('amount');
        $topupRevenueMonthGross = Subscription::where('status', 'paid')
            ->where('plan', 'like', 'topup%')
            ->where('paid_at', '>=', $startOfMonth)->sum('amount');

        $revenueQuarterNet = round($revenueQuarterGross / $vat, 2);
        $revenueMonthNet = round($revenueMonthGross / $vat, 2);
        $subRevenueMonthNet = round($subRevenueMonthGross / $vat, 2);
        $topupRevenueMonthNet = round($topupRevenueMonthGross / $vat, 2);

        // MRR = active paid subs × monthly price. Plan price is stored as
        // a quarterly fee — divide by cadence months.
        $plan = ChapaService::plans()['school'];
        $mrr = $paidActive * ($plan['price'] / max(1, $plan['cadenceMonths']));

        // ── SMS economics ──────────────────────────────────
        // Everything here is in billed SEGMENTS, which is the unit
        // the gateway invoices: Amharic is UCS-2, so almost every
        // template spans two segments and a long announcement spans
        // twelve. Every row stores its own count, so these sums are the
        // real bill rather than a row count times an average.
        // sent + delivered only — pending and failed don't cost money.

        $smsThisMonthAll = (int) SmsMessage::where('created_at', '>=', $startOfMonth)
            ->whereIn('status', ['sent', 'delivered'])->sum('segments');

        // Trial burn: segments sent BY trial schools this month. Join
        // through schools so we don't double-count by sender role.
        $smsThisMonthTrial = (int) SmsMessage::join('schools', 'schools.id', '=', 'sms_messages.school_id')
            ->where('schools.plan', 'trial')
            ->where('sms_messages.created_at', '>=', $startOfMonth)
            ->whereIn('sms_messages.status', ['sent', 'delivered'])
            ->sum('sms_messages.segments');
        $smsThisMonthPaid = $smsThisMonthAll - $smsThisMonthTrial;

        $afroSpendMonth = SmsService::costEtbForSegments($smsThisMonthAll);
        $trialBurnMonth = SmsService::costEtbForSegments($smsThisMonthTrial);
        $paidCogsMonth = SmsService::costEtbForSegments($smsThisMonthPaid);

        // Net margin (rough) for the month: revenue − the SMS gateway SMS −
        // gateway plan fee − hosting. Excludes Chapa fees and your time.
        $planFeeWithVat = round((float) config('services.sms.plan_fee_etb', 1999) * $vat, 2);
        $hostingFee = round((float) config('services.platform.hosting_fee_etb', 1500), 2);
        $netMarginMonth = round($revenueMonthNet - $afroSpendMonth - $planFeeWithVat - $hostingFee, 2);

        // ── Profitability curve: last 6 months ─────────────
        // Per-month: revenue, SMS cost, fixed costs (plan + hosting), net.
        // Six months is the right window — enough to see a trend, short
        // enough to fit on screen as a small SVG chart.
        // Two queries, not twelve. The previous shape ran a SUM plus a
        // COUNT inside the month loop — six round-trips each, and the
        // sms_messages COUNT scans six months of the largest table in
        // the schema one month at a time. Both collapse into a single
        // scan over the whole six-month window with one CASE-WHEN
        // bucket per month. CASE WHEN is portable across MySQL (prod)
        // and SQLite (tests); DATE_FORMAT/strftime are not.
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $monthStart = $now->copy()->setTimezone('Africa/Addis_Ababa')->subMonths($i)->startOfMonth();
            $months[] = ['start' => $monthStart, 'end' => $monthStart->copy()->endOfMonth()];
        }
        $windowStart = $months[0]['start']->copy()->utc();
        $windowEnd = $months[5]['end']->copy()->utc();

        $bucketSql = [];
        $bucketBindings = [];
        foreach ($months as $idx => $m) {
            $bucketSql[] = "SUM(CASE WHEN %s BETWEEN ? AND ? THEN %s ELSE 0 END) AS m{$idx}";
            $bucketBindings[] = $m['start']->copy()->utc();
            $bucketBindings[] = $m['end']->copy()->utc();
        }

        $revRow = Subscription::where('status', 'paid')
            ->whereBetween('paid_at', [$windowStart, $windowEnd])
            ->selectRaw(
                implode(', ', array_map(fn ($f) => sprintf($f, 'paid_at', 'amount'), $bucketSql)),
                $bucketBindings,
            )
            ->first();

        $smsRow = SmsMessage::whereIn('status', ['sent', 'delivered'])
            ->whereBetween('created_at', [$windowStart, $windowEnd])
            ->selectRaw(
                implode(', ', array_map(fn ($f) => sprintf($f, 'created_at', 'segments'), $bucketSql)),
                $bucketBindings,
            )
            ->first();

        $curve = [];
        foreach ($months as $idx => $m) {
            $key = 'm'.$idx;
            $rev = round(((float) ($revRow->{$key} ?? 0)) / $vat, 2);
            $smsCost = SmsService::costEtbForSegments((int) ($smsRow->{$key} ?? 0));

            $fixed = $planFeeWithVat + $hostingFee;
            $net = round($rev - $smsCost - $fixed, 2);

            $curve[] = [
                'label' => $m['start']->format('M'),
                'date' => $m['start']->format('Y-m'),
                'revenue' => $rev,
                'smsCost' => $smsCost,
                'fixed' => $fixed,
                'totalCost' => round($smsCost + $fixed, 2),
                'net' => $net,
            ];
        }

        // Schools-to-break-even: how many paying schools cover the fixed
        // costs (the SMS gateway plan + hosting) plus their own variable SMS
        // cost.
        //
        // The volume estimate is a school at App\Models\School::STUDENT_CAP
        // (800) in a normal month, walked site by site: 20 attendance days
        // at ~5% absence (800 messages), two school-wide announcements
        // (1,600), one grade round (800 — GradesController sends one
        // bundled SMS per student regardless of subject count), fee
        // reminders on the overdue tail (120), ad-hoc parent notes (~100)
        // and a handful of welcome/OTP/admin sends ≈ 3,450 messages, which
        // at the measured ~2.03 segments each is ~7,000 segments. That
        // sits under BillingGate::MONTHLY_SEGMENT_CAP, which is a ceiling
        // rather than a forecast — break-even computed at the cap would
        // flatter nobody.
        $perSchoolMrr = $plan['price'] / max(1, $plan['cadenceMonths']);
        $perSchoolSmsCost = SmsService::costEtbForSegments(self::TYPICAL_MONTHLY_SEGMENTS_PER_SCHOOL);
        $contributionPerSchool = max(1, $perSchoolMrr - $perSchoolSmsCost);
        $fixedTotal = $planFeeWithVat + $hostingFee;
        $breakEvenSchools = (int) ceil($fixedTotal / $contributionPerSchool);

        // ── Cap pressure ───────────────────────────────────
        // Per-school usage against the daily/monthly caps for paid schools
        // only (trial schools have a different gate, no per-day quota).
        // Two queries: one for monthly+daily SMS counts grouped by school,
        // one for the school metadata. Joined in PHP — N is small (paying
        // schools), so the round-trip cost is negligible vs a SQL CASE-WHEN.
        $localNow = $now->copy()->setTimezone('Africa/Addis_Ababa');
        $localMonthStart = $localNow->copy()->startOfMonth()->utc();
        $localDayStart = $localNow->copy()->startOfDay()->utc();

        $paidSchoolIds = School::where('id', '!=', 'platform-admin')
            ->where('plan', '!=', 'trial')
            ->pluck('id');

        // Single grouped query: monthlyUsed + dailyUsed per paid school,
        // both in billed segments so they line up with the segment caps
        // these percentages are drawn against.
        // CASE WHEN is portable across MySQL and SQLite (CI/tests).
        $usageRows = SmsMessage::whereIn('school_id', $paidSchoolIds)
            ->whereIn('status', ['sent', 'delivered'])
            ->where('created_at', '>=', $localMonthStart)
            ->selectRaw('school_id,
                         sum(segments) as monthly_used,
                         SUM(CASE WHEN created_at >= ? THEN segments ELSE 0 END) as daily_used',
                [$localDayStart])
            ->groupBy('school_id')
            ->get()
            ->keyBy('school_id');

        $capPressure = School::whereIn('id', $paidSchoolIds)
            ->select(['id', 'name', 'sms_topup_balance', 'topup_purchased_at', 'current_period_end'])
            ->get()
            ->map(function ($s) use ($usageRows) {
                $r = $usageRows[$s->id] ?? null;
                $monthlyUsed = (int) ($r->monthly_used ?? 0);
                $dailyUsed = (int) ($r->daily_used ?? 0);

                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'monthlyUsed' => $monthlyUsed,
                    'monthlyCap' => BillingGate::MONTHLY_SEGMENT_CAP,
                    'monthlyPct' => (int) round(($monthlyUsed / BillingGate::MONTHLY_SEGMENT_CAP) * 100),
                    'dailyUsed' => $dailyUsed,
                    'dailyCap' => BillingGate::DAILY_SEGMENT_CAP,
                    'dailyPct' => (int) round(($dailyUsed / BillingGate::DAILY_SEGMENT_CAP) * 100),
                    'topupBalance' => (int) ($s->sms_topup_balance ?? 0),
                    'topupAt' => $s->topup_purchased_at,
                    'dailyExhausted' => $dailyUsed >= BillingGate::DAILY_SEGMENT_CAP,
                    'monthlyExhausted' => $monthlyUsed >= BillingGate::MONTHLY_SEGMENT_CAP,
                ];
            })
            ->sortByDesc('monthlyPct')   // worst first — that's what needs eyes
            ->values();

        // Top-up activity (this month). Count + total SMS credits sold.
        // Revenue is computed in the Sales block above (subRevenue +
        // topupRevenue split) — referencing those here keeps one source
        // of truth so the cap section and the sales tile can't drift.
        $topupCountMonth = Subscription::where('status', 'paid')
            ->where('plan', 'like', 'topup%')
            ->where('paid_at', '>=', $startOfMonth)
            ->count();
        $topupRevenueMonth = $topupRevenueMonthGross;     // alias for the view
        $topupRevenueNet = $topupRevenueMonthNet;       // alias for the view

        // SMS credits *sold* via top-ups this month — pulls smsCredits
        // out of ChapaService::PLANS by plan code so the math stays
        // correct if you add topup_2k or topup_5k tiers later.
        $topupSmsSoldMonth = (int) Subscription::where('status', 'paid')
            ->where('plan', 'like', 'topup%')
            ->where('paid_at', '>=', $startOfMonth)
            ->get(['plan'])
            ->sum(fn ($s) => (int) (ChapaService::plans()[$s->plan]['smsCredits'] ?? 0));

        $topupBalanceTotal = (int) School::where('id', '!=', 'platform-admin')
            ->sum('sms_topup_balance');

        // Schools that hit the daily cap today — direct count from the
        // pressure list. Useful as a single number on the board.
        $dailyHitsToday = $capPressure->where('dailyExhausted', true)->count();

        // ── System health ─────────────────────────────────
        // Operational glance for the founder. All cheap aggregate counts
        // — no joins. Numbers turn red on the view when they cross
        // attention thresholds.
        //
        // sandboxSchools: schools currently flagged chapa_sandbox=true.
        // Surfaced here because every checkout these schools start runs
        // on TEST keys and (per ChapaService::activate) does NOT extend
        // live entitlement — operators need to see how many such schools
        // exist so a left-on demo flag doesn't quietly mask real billing.
        $health = [
            'failedJobs' => (int) DB::table('failed_jobs')->count(),
            'queueDepth' => (int) DB::table('jobs')->count(),
            'pendingSubs' => (int) Subscription::where('status', 'pending')->count(),
            'suspendedSchools' => (int) School::where('id', '!=', 'platform-admin')
                ->whereNotNull('suspended_at')->count(),
            'sandboxSchools' => (int) School::where('id', '!=', 'platform-admin')
                ->where('chapa_sandbox', true)->count(),
        ];

        // ── Recent activity ────────────────────────────────
        $recentSignups = School::where('id', '!=', 'platform-admin')
            ->orderByDesc('created_at')->limit(5)->get();
        $recentPaid = Subscription::where('status', 'paid')
            ->orderByDesc('paid_at')->limit(5)->with('school')->get();

        return view('admin.dashboard', compact(
            'totalSchools', 'trialSchools', 'paidActive', 'pastGrace', 'kycPending',
            'revenueQuarterGross', 'revenueQuarterNet', 'revenueMonthGross', 'revenueMonthNet',
            'subRevenueMonthNet', 'topupRevenueMonthNet',
            'mrr', 'plan',
            'smsThisMonthAll', 'smsThisMonthTrial', 'smsThisMonthPaid',
            'afroSpendMonth', 'trialBurnMonth', 'paidCogsMonth',
            'planFeeWithVat', 'hostingFee', 'netMarginMonth',
            'curve', 'breakEvenSchools', 'contributionPerSchool',
            'recentSignups', 'recentPaid',
            'capPressure', 'topupCountMonth', 'topupRevenueMonth',
            'topupRevenueNet', 'topupBalanceTotal', 'topupSmsSoldMonth', 'dailyHitsToday',
            'health'
        ));
    }
}

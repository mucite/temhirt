<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\SmsMessage;
use App\Models\Subscription;
use App\Services\BillingGate;
use App\Services\ChapaService;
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
    public function index(Request $request)
    {
        $now = now();
        $startOfMonth = $now->copy()->startOfMonth();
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
        // `count(sent + delivered)` is what AfroMessage actually bills us
        // for. Pending and failed don't cost money.
        $smsUnit = (float) config('services.sms.unit_cost_etb', 0.1725);

        $smsThisMonthAll = SmsMessage::where('created_at', '>=', $startOfMonth)
            ->whereIn('status', ['sent', 'delivered'])->count();

        // Trial burn: SMS sent BY trial schools this month. Join through
        // schools so we don't double-count by sender role.
        $smsThisMonthTrial = SmsMessage::join('schools', 'schools.id', '=', 'sms_messages.school_id')
            ->where('schools.plan', 'trial')
            ->where('sms_messages.created_at', '>=', $startOfMonth)
            ->whereIn('sms_messages.status', ['sent', 'delivered'])
            ->count();
        $smsThisMonthPaid = $smsThisMonthAll - $smsThisMonthTrial;

        $afroSpendMonth = round($smsThisMonthAll * $smsUnit * $vat, 2);
        $trialBurnMonth = round($smsThisMonthTrial * $smsUnit * $vat, 2);
        $paidCogsMonth = round($smsThisMonthPaid * $smsUnit * $vat, 2);

        // Net margin (rough) for the month: revenue − AfroMessage SMS −
        // AfroMessage plan fee − hosting. Excludes Chapa fees and your time.
        $planFeeWithVat = round((float) config('services.sms.plan_fee_etb', 1999) * $vat, 2);
        $hostingFee = round((float) config('services.platform.hosting_fee_etb', 1500), 2);
        $netMarginMonth = round($revenueMonthNet - $afroSpendMonth - $planFeeWithVat - $hostingFee, 2);

        // ── Profitability curve: last 6 months ─────────────
        // Per-month: revenue, SMS cost, fixed costs (plan + hosting), net.
        // Six months is the right window — enough to see a trend, short
        // enough to fit on screen as a small SVG chart.
        $curve = [];
        for ($i = 5; $i >= 0; $i--) {
            $monthStart = $now->copy()->subMonths($i)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();

            $revGross = (float) Subscription::where('status', 'paid')
                ->whereBetween('paid_at', [$monthStart, $monthEnd])
                ->sum('amount');
            $rev = round($revGross / $vat, 2);

            $smsCount = (int) SmsMessage::whereBetween('created_at', [$monthStart, $monthEnd])
                ->whereIn('status', ['sent', 'delivered'])
                ->count();
            $smsCost = round($smsCount * $smsUnit * $vat, 2);

            $fixed = $planFeeWithVat + $hostingFee;
            $net = round($rev - $smsCost - $fixed, 2);

            $curve[] = [
                'label' => $monthStart->format('M'),
                'date' => $monthStart->format('Y-m'),
                'revenue' => $rev,
                'smsCost' => $smsCost,
                'fixed' => $fixed,
                'totalCost' => round($smsCost + $fixed, 2),
                'net' => $net,
            ];
        }

        // Schools-to-break-even: how many paying schools cover the fixed
        // costs (AfroMessage plan + hosting) plus their own variable SMS
        // cost. ~2K SMS/school/month is the volume estimate from the
        // retention comment in routes/console.php.
        $perSchoolMrr = $plan['price'] / max(1, $plan['cadenceMonths']);
        $perSchoolSmsCost = 2000 * $smsUnit * $vat;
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
        $localMonthStart = $localNow->copy()->startOfMonth();
        $localDayStart = $localNow->copy()->startOfDay();

        $paidSchoolIds = School::where('id', '!=', 'platform-admin')
            ->where('plan', '!=', 'trial')
            ->pluck('id');

        // Single grouped query: monthlyUsed + dailyUsed per paid school.
        // CASE WHEN is portable across MySQL and SQLite (CI/tests).
        $usageRows = SmsMessage::whereIn('school_id', $paidSchoolIds)
            ->whereIn('status', ['sent', 'delivered'])
            ->where('created_at', '>=', $localMonthStart)
            ->selectRaw('school_id,
                         count(*) as monthly_used,
                         SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as daily_used',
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
                    'monthlyCap' => BillingGate::MONTHLY_SMS_CAP,
                    'monthlyPct' => (int) round(($monthlyUsed / BillingGate::MONTHLY_SMS_CAP) * 100),
                    'dailyUsed' => $dailyUsed,
                    'dailyCap' => BillingGate::DAILY_SMS_CAP,
                    'dailyPct' => (int) round(($dailyUsed / BillingGate::DAILY_SMS_CAP) * 100),
                    'topupBalance' => (int) ($s->sms_topup_balance ?? 0),
                    'topupAt' => $s->topup_purchased_at,
                    'dailyExhausted' => $dailyUsed >= BillingGate::DAILY_SMS_CAP,
                    'monthlyExhausted' => $monthlyUsed >= BillingGate::MONTHLY_SMS_CAP,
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

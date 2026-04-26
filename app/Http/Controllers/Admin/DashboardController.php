<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\SmsMessage;
use App\Models\Subscription;
use App\Services\BillingGate;
use App\Services\ChapaService;
use Illuminate\Http\Request;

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
        $now          = now();
        $startOfMonth = $now->copy()->startOfMonth();
        $startOfQuarter = $now->copy()->subDays(90);
        $graceCutoff  = $now->copy()->subDays(BillingGate::GRACE_DAYS);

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
        $vat = 1 + ((float) config('services.sms.vat_pct', 15) / 100);
        $revenueQuarterGross = Subscription::where('status', 'paid')
            ->where('paid_at', '>=', $startOfQuarter)->sum('amount');
        $revenueMonthGross = Subscription::where('status', 'paid')
            ->where('paid_at', '>=', $startOfMonth)->sum('amount');

        $revenueQuarterNet = round($revenueQuarterGross / $vat, 2);
        $revenueMonthNet   = round($revenueMonthGross / $vat, 2);

        // MRR = active paid subs × monthly price. Plan price is stored as
        // a quarterly fee — divide by cadence months.
        $plan = ChapaService::PLANS['school'];
        $mrr  = $paidActive * ($plan['price'] / max(1, $plan['cadenceMonths']));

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

        $afroSpendMonth   = round($smsThisMonthAll * $smsUnit * $vat, 2);
        $trialBurnMonth   = round($smsThisMonthTrial * $smsUnit * $vat, 2);
        $paidCogsMonth    = round($smsThisMonthPaid * $smsUnit * $vat, 2);

        // Net margin (rough) for the month: revenue − AfroMessage SMS −
        // AfroMessage plan fee − hosting. Excludes Chapa fees and your time.
        $planFeeWithVat = round((float) config('services.sms.plan_fee_etb', 1999) * $vat, 2);
        $hostingFee     = round((float) config('services.platform.hosting_fee_etb', 1500), 2);
        $netMarginMonth = round($revenueMonthNet - $afroSpendMonth - $planFeeWithVat - $hostingFee, 2);

        // ── Profitability curve: last 6 months ─────────────
        // Per-month: revenue, SMS cost, fixed costs (plan + hosting), net.
        // Six months is the right window — enough to see a trend, short
        // enough to fit on screen as a small SVG chart.
        $curve = [];
        for ($i = 5; $i >= 0; $i--) {
            $monthStart = $now->copy()->subMonths($i)->startOfMonth();
            $monthEnd   = $monthStart->copy()->endOfMonth();

            $revGross = (float) Subscription::where('status', 'paid')
                ->whereBetween('paid_at', [$monthStart, $monthEnd])
                ->sum('amount');
            $rev = round($revGross / $vat, 2);

            $smsCount = (int) SmsMessage::whereBetween('created_at', [$monthStart, $monthEnd])
                ->whereIn('status', ['sent', 'delivered'])
                ->count();
            $smsCost  = round($smsCount * $smsUnit * $vat, 2);

            $fixed = $planFeeWithVat + $hostingFee;
            $net   = round($rev - $smsCost - $fixed, 2);

            $curve[] = [
                'label'     => $monthStart->format('M'),
                'date'      => $monthStart->format('Y-m'),
                'revenue'   => $rev,
                'smsCost'   => $smsCost,
                'fixed'     => $fixed,
                'totalCost' => round($smsCost + $fixed, 2),
                'net'       => $net,
            ];
        }

        // Schools-to-break-even: how many paying schools cover the fixed
        // costs (AfroMessage plan + hosting) plus their own variable SMS
        // cost. ~2K SMS/school/month is the volume estimate from the
        // retention comment in routes/console.php.
        $perSchoolMrr          = $plan['price'] / max(1, $plan['cadenceMonths']);
        $perSchoolSmsCost      = 2000 * $smsUnit * $vat;
        $contributionPerSchool = max(1, $perSchoolMrr - $perSchoolSmsCost);
        $fixedTotal            = $planFeeWithVat + $hostingFee;
        $breakEvenSchools      = (int) ceil($fixedTotal / $contributionPerSchool);

        // ── Recent activity ────────────────────────────────
        $recentSignups = School::where('id', '!=', 'platform-admin')
            ->orderByDesc('created_at')->limit(5)->get();
        $recentPaid = Subscription::where('status', 'paid')
            ->orderByDesc('paid_at')->limit(5)->with('school')->get();

        return view('admin.dashboard', compact(
            'totalSchools', 'trialSchools', 'paidActive', 'pastGrace', 'kycPending',
            'revenueQuarterGross', 'revenueQuarterNet', 'revenueMonthGross', 'revenueMonthNet',
            'mrr', 'plan',
            'smsThisMonthAll', 'smsThisMonthTrial', 'smsThisMonthPaid',
            'afroSpendMonth', 'trialBurnMonth', 'paidCogsMonth',
            'planFeeWithVat', 'hostingFee', 'netMarginMonth',
            'curve', 'breakEvenSchools', 'contributionPerSchool',
            'recentSignups', 'recentPaid'
        ));
    }
}

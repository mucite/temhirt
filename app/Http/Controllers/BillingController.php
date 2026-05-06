<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthSchool;
use App\Models\Session as SessionRow;
use App\Models\Subscription;
use App\Services\BillingGate;
use App\Services\ChapaService;
use Illuminate\Http\Request;

class BillingController extends Controller
{
    public function show(Request $request, ChapaService $chapa)
    {
        $me = $request->attributes->get('me');

        // Return-from-Chapa flow: when the user lands here with ?tx_ref=...
        // the webhook may not have arrived yet (or the user is testing).
        // Verify directly with Chapa and activate, so the page reflects the
        // paid state immediately. Scoped to this school's subs only.
        if ($txRef = $request->query('tx_ref')) {
            $sub = Subscription::where('id', $txRef)
                ->where('school_id', $me->school_id)
                ->first();
            if ($sub && $sub->status === 'pending') {
                $verify = $chapa->verifyTransaction($txRef);
                if ($verify['ok'] && ($verify['status'] ?? null) === 'success') {
                    $chapa->activate($txRef, $verify['reference'] ?? null);
                }
            }
        }

        $status = BillingGate::status($me->school_id);
        $recentSubs = Subscription::where('school_id', $me->school_id)
            ->orderByDesc('created_at')->limit(5)->get();

        $justPaid = $request->query('tx_ref')
            ? $recentSubs->firstWhere('id', $request->query('tx_ref'))
            : null;

        // Surface a resumable pending checkout to the page so the principal
        // sees a "Continue payment" CTA instead of starting over. Hidden
        // when we just came back from a successful Chapa redirect — the
        // verify call above will have already flipped the row to paid.
        $resumable = $chapa->findResumablePending($me->school_id, 'school');

        $plan = ChapaService::plans()['school'];
        $topupPlan = ChapaService::plans()['topup_1k'] ?? null;

        // Surface sandbox state to the view. Three distinct signals:
        //   - schoolInSandbox: the school's chapa_sandbox flag is set, so
        //     EVERY new checkout will run on TEST keys and won't extend
        //     entitlement (see ChapaService::activate). The principal
        //     should know before clicking Subscribe.
        //   - justPaidSandbox: the row we just verified back from Chapa
        //     was a sandbox transaction. Tell them their period was NOT
        //     extended so they don't think the payment "took".
        //   - hasSandboxPaid: any prior sandbox-paid sub exists. Without
        //     this, the redirect-time banner disappears on next navigation
        //     and the principal is left looking at "Paid 11,800" in history
        //     while the status card still reads "Trial · 12 days left" —
        //     a contradiction with no on-screen explanation.
        $schoolInSandbox = (bool) ($me->school->chapa_sandbox ?? false);
        $justPaidSandbox = $justPaid && (bool) $justPaid->is_sandbox;
        $hasSandboxPaid = Subscription::where('school_id', $me->school_id)
            ->where('is_sandbox', true)
            ->where('status', 'paid')
            ->exists();

        return view('settings.billing', [
            'status' => $status,
            'recentSubs' => $recentSubs,
            'justPaid' => $justPaid,
            'resumable' => $resumable,
            'plan' => $plan,
            'topupPlan' => $topupPlan,
            'schoolInSandbox' => $schoolInSandbox,
            'justPaidSandbox' => $justPaidSandbox,
            'hasSandboxPaid' => $hasSandboxPaid,
        ]);
    }

    public function startCheckout(Request $request, ChapaService $chapa)
    {
        $me = $request->attributes->get('me');

        // KYC gate: paid checkout is only unlocked after the platform has
        // verified the school's identity (license number, principal phone
        // call, etc.). Trial usage is unaffected.
        if (! $me->school || ! $me->school->isKycVerified()) {
            return back()->with('error', __('bill.kycPending'));
        }

        // If the principal already has a live pending checkout, do not
        // silently start a second one — that would leave a pending row
        // half-open while a fresh Chapa session ran in parallel. Bounce
        // back to the billing page; the "Continue payment / Cancel this
        // attempt" banner forces them to make an explicit choice.
        if ($chapa->findResumablePending($me->school_id, 'school')) {
            return redirect()->route('settings.billing')
                ->with('error', __('bill.pendingExists'));
        }

        // Supersede any older expired pendings so the history shows
        // exactly one open attempt at a time, then start a fresh Chapa
        // session.
        $chapa->supersedePendings($me->school_id);

        // Two different bases on purpose:
        //   - webhookBase: where Chapa's *servers* POST the result. Must
        //     be the canonical, public, stable URL — APP_URL.
        //   - returnBase: where the *browser* lands after payment. Must
        //     be the exact same origin the principal is browsing right
        //     now, otherwise the tmh_session cookie won't be sent on
        //     return and they'd hit /login instead of /settings/billing.
        $webhookBase = config('app.url') ?: $request->getSchemeAndHttpHost();
        $returnBase = $request->getSchemeAndHttpHost();
        $r = $chapa->initialize($me->school_id, $me->id, 'school', $webhookBase, $returnBase);

        if (! $r['ok']) {
            return back()->with('error', $r['error'] ?? 'Checkout failed');
        }

        // Grant a 90-min grace on the current session so the idle-kill in
        // AuthSchool doesn't fire while the principal is on the Chapa
        // hosted page typing OTPs. Naturally expires; nothing to clean up.
        if ($sessionId = $request->cookie(AuthSchool::SESSION_COOKIE)) {
            SessionRow::where('id', $sessionId)->update([
                'chapa_checkout_until' => now()->addMinutes(90),
            ]);
        }

        return redirect()->away($r['checkoutUrl']);
    }

    /**
     * Explicit "I'm abandoning this attempt" — cancels every pending row
     * for this school so the principal can start a fresh Chapa session.
     * Wired to the "Cancel this attempt" link on the billing page.
     */
    public function cancelPending(Request $request, ChapaService $chapa)
    {
        $me = $request->attributes->get('me');
        $chapa->supersedePendings($me->school_id);

        return redirect()->route('settings.billing')
            ->with('toast', __('bill.pendingCancelled'));
    }

    /**
     * Start a Chapa checkout for a one-time SMS top-up bundle. Same flow
     * as startCheckout() but with plan='topup_1k' — the webhook routes
     * the payment to ChapaService::creditTopup() instead of extending
     * current_period_end.
     *
     * KYC-gated: a school that hasn't been verified can't buy top-ups
     * (mirrors the subscription rule). Trial schools also can't buy —
     * top-ups are paid-tier only since they exist to extend the paid
     * monthly bucket, not to bypass the trial cap.
     */
    public function startTopup(Request $request, ChapaService $chapa)
    {
        $me = $request->attributes->get('me');

        if (! $me->school || ! $me->school->isKycVerified()) {
            return back()->with('error', __('bill.kycPending'));
        }
        if ($me->school->plan === 'trial') {
            return back()->with('error', __('bill.topup.trialOnly'));
        }

        // Don't open a top-up checkout while a regular subscription
        // checkout is mid-flight — two simultaneous Chapa sessions
        // confuse principals and create messy billing history.
        if ($chapa->findResumablePending($me->school_id, 'school')) {
            return redirect()->route('settings.billing')
                ->with('error', __('bill.pendingExists'));
        }

        $webhookBase = config('app.url') ?: $request->getSchemeAndHttpHost();
        $returnBase = $request->getSchemeAndHttpHost();
        $r = $chapa->initialize($me->school_id, $me->id, 'topup_1k', $webhookBase, $returnBase);

        if (! $r['ok']) {
            return back()->with('error', $r['error'] ?? 'Top-up checkout failed');
        }

        if ($sessionId = $request->cookie(AuthSchool::SESSION_COOKIE)) {
            SessionRow::where('id', $sessionId)->update([
                'chapa_checkout_until' => now()->addMinutes(90),
            ]);
        }

        return redirect()->away($r['checkoutUrl']);
    }
}

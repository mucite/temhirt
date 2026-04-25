<?php

namespace App\Http\Controllers;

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

        $status     = BillingGate::status($me->school_id);
        $recentSubs = Subscription::where('school_id', $me->school_id)
            ->orderByDesc('created_at')->limit(5)->get();

        $justPaid = $request->query('tx_ref')
            ? $recentSubs->firstWhere('id', $request->query('tx_ref'))
            : null;

        $plan = ChapaService::PLANS['school'];

        return view('settings.billing', [
            'status'     => $status,
            'recentSubs' => $recentSubs,
            'justPaid'   => $justPaid,
            'plan'       => $plan,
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

        $appBase = config('app.url') ?: $request->getSchemeAndHttpHost();
        $r = $chapa->initialize($me->school_id, $me->id, 'school', $appBase);

        if (! $r['ok']) {
            return back()->with('error', $r['error'] ?? 'Checkout failed');
        }
        return redirect()->away($r['checkoutUrl']);
    }

}

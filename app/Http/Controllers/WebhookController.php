<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use App\Services\ChapaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function chapa(Request $request, ChapaService $chapa): JsonResponse
    {
        $raw = $request->getContent();
        $sig = $request->header('Chapa-Signature') ?? $request->header('X-Chapa-Signature');

        if (! $chapa->verifyWebhookSignature($raw, $sig)) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $body = json_decode($raw, true) ?? [];
        $txRef = $body['tx_ref'] ?? $body['trx_ref'] ?? null;
        if (! $txRef) {
            return response()->json(['error' => 'Missing tx_ref'], 400);
        }

        $verify = $chapa->verifyTransaction($txRef);
        if ($verify['status'] === 'failed') {
            $chapa->fail($txRef, $verify['error'] ?? 'status=failed');

            return response()->json(['ok' => false, 'status' => 'failed']);
        }
        if ($verify['status'] !== 'success') {
            // Still processing, Chapa unreachable, or an amount mismatch:
            // nothing is decided yet. A 503 makes Chapa retry; the hourly
            // sweep settles it otherwise.
            return response()->json(['ok' => false, 'status' => $verify['status']], 503);
        }

        $r = $chapa->activate($txRef, $verify['reference'] ?? $body['reference'] ?? null);
        if (! $r['ok']) {
            return response()->json(['error' => $r['error'] ?? 'Not found'], 404);
        }

        return response()->json(['ok' => true, 'alreadyApplied' => $r['alreadyApplied']]);
    }

    /**
     * Chapa's per-checkout callback_url: an unsigned GET carrying
     * ?trx_ref=&status=. Nothing in the request is trusted — the only
     * thing it can do is make us ask Chapa about a pending checkout and
     * activate it if Chapa confirms payment. It never marks a checkout
     * failed, so a forged call can't cancel someone's in-flight payment.
     */
    public function chapaCallback(Request $request, ChapaService $chapa): JsonResponse
    {
        $txRef = (string) ($request->query('trx_ref') ?? $request->query('tx_ref') ?? '');
        $sub = $txRef !== '' ? Subscription::find($txRef) : null;
        if (! $sub || $sub->status !== 'pending') {
            return response()->json(['ok' => true]);
        }

        $verify = $chapa->verifyTransaction($txRef);
        if ($verify['status'] === 'success') {
            $chapa->activate($txRef, $verify['reference'] ?? $request->query('ref_id'));
        }

        return response()->json(['ok' => true]);
    }
}

<?php

namespace App\Http\Controllers;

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
        if (! $verify['ok'] || $verify['status'] !== 'success') {
            $chapa->fail($txRef, $verify['error'] ?? "status={$verify['status']}");

            return response()->json(['ok' => false, 'status' => $verify['status']]);
        }

        $r = $chapa->activate($txRef, $verify['reference'] ?? $body['reference'] ?? null);
        if (! $r['ok']) {
            return response()->json(['error' => $r['error'] ?? 'Not found'], 404);
        }

        return response()->json(['ok' => true, 'alreadyApplied' => $r['alreadyApplied']]);
    }
}

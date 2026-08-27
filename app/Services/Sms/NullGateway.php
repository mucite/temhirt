<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fake-but-honest gateway for local development and any environment
 * that legitimately has no SMS credentials yet. Records every "send"
 * to laravel.log under a recognisable channel so a developer poking
 * the system can see exactly what the parent *would* have received.
 *
 * Returns success so the SmsService gates exercise their normal happy
 * path — status='sent' rows in the log, downstream toasts and counts
 * read truthfully — without ever hitting the gateway's API. Drops the
 * 401-with-empty-token error class entirely for setups whose .env has
 * SMS_API_KEY left blank during onboarding.
 *
 * Bound by AppServiceProvider when SMS_DRIVER='null' OR when
 * SMS_DRIVER='afromessage' but SMS_API_KEY is empty (auto-fallback).
 * Production refuses to deploy with __FILL__ placeholders, so the
 * auto-fallback only ever activates in dev / staging where the key
 * is genuinely intended to be empty.
 */
final class NullGateway implements SmsGateway
{
    public function send(string $to, string $body, ?string $senderOverride = null): array
    {
        Log::channel('stack')->info('[sms.null.send]', [
            'to' => $to,
            'sender' => $senderOverride,
            'body' => $body,
        ]);

        return ['success' => true, 'providerRef' => 'null-'.Str::random(12)];
    }

    public function bulkSendSameBody(array $phones, string $body, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        Log::channel('stack')->info('[sms.null.bulkSameBody]', [
            'count' => count($phones),
            'sender' => $senderOverride,
            'campaign' => $campaignName,
            'body' => $body,
            'sample_phones' => array_slice($phones, 0, 3),
        ]);

        return ['success' => true, 'campaignId' => 'null-bulk-'.Str::random(8)];
    }

    public function bulkSendPersonalized(array $items, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        Log::channel('stack')->info('[sms.null.bulkPersonalized]', [
            'count' => count($items),
            'sender' => $senderOverride,
            'campaign' => $campaignName,
            'sample_items' => array_slice($items, 0, 3),
        ]);

        return ['success' => true, 'campaignId' => 'null-bulk-personalized-'.Str::random(8)];
    }
}

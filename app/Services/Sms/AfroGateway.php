<?php

namespace App\Services\Sms;

use App\Models\School;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AfroMessage implementation of the SmsGateway contract. The rest of the
 * app depends on the SmsGateway interface, so swapping providers is a
 * one-binding change in AppServiceProvider.
 */
final class AfroGateway implements SmsGateway
{
    private const ENDPOINT = 'https://api.afromessage.com/api/send';

    private const BULK_ENDPOINT = 'https://api.afromessage.com/api/bulk_send';

    public function send(string $to, string $body, ?string $senderOverride = null): array
    {
        $apiKey = (string) config('services.sms.api_key', '');
        $sender = $senderOverride ?: School::platformDefaultSender();

        try {
            // GET form is the most reliable for Unicode (Amharic) bodies.
            // The Bearer JWT already encodes the identifier — passing a
            // `from` makes AfroMessage return 401-12.
            $res = Http::withToken($apiKey)
                ->timeout(10)
                ->get(self::ENDPOINT, [
                    'sender' => $sender,
                    'to' => $to,
                    'message' => $body,
                ]);

            $raw = $res->body();
            if ($raw === '') {
                Log::warning('[SMS] provider empty response body', ['status' => $res->status()]);

                return ['success' => false, 'error' => 'sms.error.emptyResponse'];
            }

            $data = json_decode($raw, true);
            if (! is_array($data)) {
                Log::warning('[SMS] provider returned non-JSON', ['status' => $res->status(), 'body' => $raw]);

                return ['success' => false, 'error' => 'sms.error.malformedResponse'];
            }

            if (($data['acknowledge'] ?? null) === 'success') {
                return [
                    'success' => true,
                    'providerRef' => $data['response']['message_id'] ?? null,
                ];
            }

            // AfroMessage returned a 2xx HTTP but acknowledge != success.
            // Walk the response shape; AfroMessage's actual error
            // payload (per their /api/send 200-error response) puts a
            // bare string into response.errors[]:
            //   {"acknowledge":"error","response":{"errors":["…"]}}
            // Older variants and other endpoints used objects with
            // .description/.message; we still handle those.
            $reason = self::extractAfroError($data);

            if ($reason === null) {
                Log::warning('[SMS] provider rejected with unrecognised payload', [
                    'status' => $res->status(),
                    'payload' => $data,
                ]);
                $reason = 'sms.error.unexpectedResponse';
            }

            return ['success' => false, 'error' => $reason];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function bulkSendSameBody(array $phones, string $body, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        return $this->bulkPost([
            'to' => array_values($phones),
            'message' => $body,
        ], $senderOverride, $campaignName, count($phones));
    }

    public function bulkSendPersonalized(array $items, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        $to = array_map(fn ($i) => ['to' => $i['phone'], 'message' => $i['body']], $items);

        return $this->bulkPost(['to' => $to], $senderOverride, $campaignName, count($items));
    }

    /** @return array{success:bool, campaignId?:string, error?:string} */
    private function bulkPost(array $payload, ?string $senderOverride, ?string $campaignName, int $count): array
    {
        if ($count === 0) {
            return ['success' => true, 'campaignId' => null];
        }

        $apiKey = (string) config('services.sms.api_key', '');
        $sender = $senderOverride ?: School::platformDefaultSender();

        // The Bearer JWT already encodes the identifier — passing a `from`
        // makes AfroMessage return 401-12.
        $body = array_merge($payload, [
            'sender' => $sender,
            'campaign' => $campaignName ?: 'temhirt_'.now()->format('Ymd_His'),
        ]);

        try {
            $res = Http::withToken($apiKey)
                ->timeout(30)
                ->acceptJson()
                ->asJson()
                ->post(self::BULK_ENDPOINT, $body);

            $data = $res->json();
            if (! is_array($data)) {
                Log::warning('[SMS] provider returned non-JSON (bulk)', ['status' => $res->status(), 'body' => $res->body() ?: '']);

                return ['success' => false, 'error' => 'sms.error.malformedResponse'];
            }

            if (($data['acknowledge'] ?? null) === 'success') {
                return [
                    'success' => true,
                    'campaignId' => $data['response']['campaign_id'] ?? null,
                ];
            }

            // Same shared parser as the single-send path — see send()
            // and extractAfroError().
            $reason = self::extractAfroError($data);

            if ($reason === null) {
                Log::warning('[SMS] provider bulk rejected with unrecognised payload', [
                    'status' => $res->status(),
                    'payload' => $data,
                ]);
                $reason = 'sms.error.unexpectedResponse';
            }

            return ['success' => false, 'error' => $reason];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Extract a SHORT, principal-friendly rejection reason from an
     * AfroMessage "acknowledge != success" payload. The full raw
     * reason still gets logged for support diagnosis; this returns
     * just the category the principal can scan in 2 seconds.
     *
     * Categorisation is keyword-driven against the raw text — exact
     * patterns AfroMessage uses for their major failure modes:
     *
     *   sender / short code / approved → "Sender name not approved yet"
     *   credit / balance / insufficient → "SMS provider out of credit"
     *   token / unauthor / 401         → "SMS provider authentication failed"
     *   phone / number / format        → "Invalid phone number"
     *
     * Falls back to "SMS provider rejected the message" when nothing
     * matches — short, honest, no jargon. The full raw text + payload
     * goes to the laravel.log warning channel for support to pull on.
     *
     * @param  array<mixed>  $data
     */
    private static function extractAfroError(array $data): ?string
    {
        $raw = self::rawAfroErrorString($data);
        if ($raw === null) {
            return null;
        }

        // Always log the verbatim text + payload so support can read
        // exactly what AfroMessage said even though the principal
        // sees only the short category. Same warning channel the
        // existing non-JSON logger uses.
        Log::warning('[SMS] provider rejection', [
            'raw' => $raw,
            'payload' => $data,
        ]);

        $hay = mb_strtolower($raw);

        // Returns a translation KEY (sms.error.*) — not the rendered
        // string. The view (/sms-log) renders error_message through
        // __() so it picks up the principal's UI locale at display
        // time rather than locking in whatever locale the queue
        // worker happened to run under. Unknown / legacy literal
        // error strings pass through __() unchanged, so this is
        // backward-safe.
        // Order matters — sender-id rejection text often contains
        // "approved" too, so we check it first.
        if (str_contains($hay, 'sender') || str_contains($hay, 'short code') || str_contains($hay, 'identifier')) {
            return 'sms.error.senderNotApproved';
        }
        if (str_contains($hay, 'credit') || str_contains($hay, 'balance') || str_contains($hay, 'insufficient')) {
            return 'sms.error.outOfCredit';
        }
        if (str_contains($hay, 'unauthor') || str_contains($hay, 'token') || str_contains($hay, '401')) {
            return 'sms.error.authProblem';
        }
        if (str_contains($hay, 'phone') || str_contains($hay, 'number')) {
            return 'sms.error.invalidPhone';
        }

        return 'sms.error.refused';
    }

    /**
     * Pull the raw rejection text from AfroMessage's payload. Handles
     * every shape we've observed (bare-string errors[], object errors[]
     * with .description / .message, response.error, response.message,
     * root .message / .error). Returns null when nothing matches.
     *
     * @param  array<mixed>  $data
     */
    private static function rawAfroErrorString(array $data): ?string
    {
        $resp = $data['response'] ?? null;
        $errors = is_array($resp) ? ($resp['errors'] ?? null) : null;

        if (is_array($errors) && ! empty($errors)) {
            $first = $errors[0];
            if (is_string($first) && $first !== '') {
                return $first;
            }
            if (is_array($first)) {
                $fromObj = $first['description'] ?? $first['message'] ?? null;
                if (is_string($fromObj) && $fromObj !== '') {
                    return $fromObj;
                }
            }
        }
        if (is_string($errors) && $errors !== '') {
            return $errors;
        }

        foreach (['error', 'message'] as $key) {
            $v = is_array($resp) ? ($resp[$key] ?? null) : null;
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        foreach (['message', 'error'] as $key) {
            $v = $data[$key] ?? null;
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }

        return null;
    }
}

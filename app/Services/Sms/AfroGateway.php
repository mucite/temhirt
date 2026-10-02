<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Gateway implementation of the SmsGateway contract. The rest of the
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
        // SmsService::resolveSender + the per-call sender-allocation gate
        // refuse before we get here when no sender is configured. If we
        // got here without one, that's a programming error — fail
        // defensively rather than silently sending with an empty sender.
        $sender = $senderOverride;
        if ($sender === null || $sender === '') {
            return ['success' => false, 'error' => 'sms.error.senderNotAllocated'];
        }

        try {
            // GET form is the most reliable for Unicode (Amharic) bodies.
            // The Bearer JWT already encodes the identifier — passing a
            // `from` makes the SMS gateway return 401-12.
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

                return ['success' => false, 'error' => 'sms.error.emptyResponse', 'providerError' => 'HTTP '.$res->status().' (empty body)'];
            }

            $data = json_decode($raw, true);
            if (! is_array($data)) {
                Log::warning('[SMS] provider returned non-JSON', ['status' => $res->status(), 'body' => $raw]);

                return ['success' => false, 'error' => 'sms.error.malformedResponse', 'providerError' => self::clip($raw)];
            }

            if (($data['acknowledge'] ?? null) === 'success') {
                return [
                    'success' => true,
                    'providerRef' => $data['response']['message_id'] ?? null,
                ];
            }

            // The gateway returned a 2xx HTTP but acknowledge != success.
            // Walk the response shape; the gateway's actual error
            // payload (per their /api/send 200-error response) puts a
            // bare string into response.errors[]:
            //   {"acknowledge":"error","response":{"errors":["…"]}}
            // Older variants and other endpoints used objects with
            // .description/.message; we still handle those.
            $providerError = self::rawAfroErrorString($data);
            $reason = self::extractAfroError($data);

            if ($reason === null) {
                Log::warning('[SMS] provider rejected with unrecognised payload', [
                    'status' => $res->status(),
                    'payload' => $data,
                ]);
                $reason = 'sms.error.unexpectedResponse';
            }

            return [
                'success' => false,
                'error' => $reason,
                'providerError' => self::clip($providerError ?? (string) json_encode($data, JSON_UNESCAPED_UNICODE)),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'providerError' => self::clip($e->getMessage())];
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

    /** @return array{success:bool, campaignId?:string, error?:string, providerError?:string} */
    private function bulkPost(array $payload, ?string $senderOverride, ?string $campaignName, int $count): array
    {
        if ($count === 0) {
            return ['success' => true, 'campaignId' => null];
        }

        $apiKey = (string) config('services.sms.api_key', '');
        $sender = $senderOverride;
        if ($sender === null || $sender === '') {
            // Defensive — SmsService should refuse before we get here.
            return ['success' => false, 'error' => 'sms.error.senderNotAllocated'];
        }

        // The Bearer JWT already encodes the identifier — passing a `from`
        // makes /api/send return 401-12. The bulk endpoint, however, can
        // require an explicit `from` when the account has more than one
        // short code registered. Pass it ONLY when SMS_IDENTIFIER_ID is
        // set; leave the field absent (not empty) otherwise so the
        // default identifier resolution still works.
        $body = array_merge($payload, [
            'sender' => $sender,
            'campaign' => $campaignName ?: 'temhirt_'.now()->format('Ymd_His'),
        ]);
        $identifierId = (string) config('services.sms.identifier_id', '');
        if ($identifierId !== '') {
            $body['from'] = $identifierId;
        }

        try {
            $res = Http::withToken($apiKey)
                ->timeout(30)
                ->acceptJson()
                ->asJson()
                ->post(self::BULK_ENDPOINT, $body);

            $data = $res->json();
            if (! is_array($data)) {
                Log::warning('[SMS] provider returned non-JSON (bulk)', ['status' => $res->status(), 'body' => $res->body() ?: '']);

                return ['success' => false, 'error' => 'sms.error.malformedResponse', 'providerError' => self::clip($res->body() ?: 'HTTP '.$res->status())];
            }

            if (($data['acknowledge'] ?? null) === 'success') {
                return [
                    'success' => true,
                    'campaignId' => $data['response']['campaign_id'] ?? null,
                ];
            }

            // Same shared parser as the single-send path — see send()
            // and extractAfroError().
            $providerError = self::rawAfroErrorString($data);
            $reason = self::extractAfroError($data);

            if ($reason === null) {
                Log::warning('[SMS] provider bulk rejected with unrecognised payload', [
                    'status' => $res->status(),
                    'payload' => $data,
                ]);
                $reason = 'sms.error.unexpectedResponse';
            }

            return [
                'success' => false,
                'error' => $reason,
                'providerError' => self::clip($providerError ?? (string) json_encode($data, JSON_UNESCAPED_UNICODE)),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'providerError' => self::clip($e->getMessage())];
        }
    }

    /**
     * Extract a SHORT, principal-friendly rejection reason from an
     * Gateway "acknowledge != success" payload. The full raw
     * reason still gets logged for support diagnosis; this returns
     * just the category the principal can scan in 2 seconds.
     *
     * Categorisation is keyword-driven against the raw text — exact
     * patterns the gateway uses for its major failure modes:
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
        // exactly what the SMS gateway said even though the principal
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
        //
        // Order matters: the gateway's bulk endpoint commonly returns
        // a sender-permission rejection that mentions "phone numbers"
        // (e.g. "Phone numbers in this request are not authorized for
        // this sender"). Earlier we matched on bare "phone" and tagged
        // the whole batch as invalidPhone — schools then chased
        // ghosts in their parent contact list while the real problem
        // was sender-id approval. So sender-permission keywords
        // ("approved", "authorized", "permission", "registered")
        // pre-empt the phone bucket, and the phone bucket itself now
        // requires a malformedness keyword nearby (format / invalid)
        // before claiming "invalid phone number".
        // Auth runs first so "Unauthorised — token expired" doesn't get
        // pulled into the sender bucket via its trailing "authorised"
        // substring. The sender bucket is the broadest expansion below.
        if (str_contains($hay, 'unauthor') || str_contains($hay, 'token') || str_contains($hay, '401')) {
            return 'sms.error.authProblem';
        }
        $isSenderPermission = str_contains($hay, 'sender')
            || str_contains($hay, 'short code')
            || str_contains($hay, 'identifier')
            || str_contains($hay, 'approved')
            || str_contains($hay, 'authorized')
            || str_contains($hay, 'authorised')
            || str_contains($hay, 'permission')
            || str_contains($hay, 'registered');
        if ($isSenderPermission) {
            return 'sms.error.senderNotApproved';
        }
        if (str_contains($hay, 'credit') || str_contains($hay, 'balance') || str_contains($hay, 'insufficient')) {
            return 'sms.error.outOfCredit';
        }
        // Phone-bucket: only when the text reads as an actual phone-
        // shape complaint. "phone format invalid" / "invalid number"
        // / "incorrect phone" qualify; bare "phone numbers" alongside
        // a permission keyword does not.
        $phoneMentioned = str_contains($hay, 'phone') || str_contains($hay, 'number');
        $shapeComplaint = str_contains($hay, 'format')
            || str_contains($hay, 'invalid')
            || str_contains($hay, 'incorrect')
            || str_contains($hay, 'malformed');
        if ($phoneMentioned && $shapeComplaint) {
            return 'sms.error.invalidPhone';
        }

        return 'sms.error.refused';
    }

    /**
     * Fit raw provider text into the sms_messages.provider_error column.
     */
    private static function clip(string $text): string
    {
        return mb_substr($text, 0, 1000);
    }

    /**
     * Pull the raw rejection text from the gateway's payload. Handles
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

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
                return ['success' => false, 'error' => "SMS provider {$res->status()} (empty body)"];
            }

            $data = json_decode($raw, true);
            if (! is_array($data)) {
                $snippet = mb_substr(preg_replace('/\s+/', ' ', $raw), 0, 200);
                Log::warning('[SMS] provider returned non-JSON', ['status' => $res->status(), 'body' => $raw]);

                return ['success' => false, 'error' => "SMS provider non-JSON ({$res->status()}): {$snippet}"];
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
                $snippet = mb_substr(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300);
                $reason = "rejected ({$res->status()}) — {$snippet}";
            }

            return ['success' => false, 'error' => "SMS provider: {$reason}"];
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
                $snippet = mb_substr(preg_replace('/\s+/', ' ', $res->body() ?: ''), 0, 200);
                Log::warning('[SMS] provider returned non-JSON (bulk)', ['status' => $res->status(), 'body' => $res->body() ?: '']);

                return ['success' => false, 'error' => "SMS provider bulk non-JSON ({$res->status()}): {$snippet}"];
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
                $snippet = mb_substr(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300);
                $reason = "rejected ({$res->status()}) — {$snippet}";
            }

            return ['success' => false, 'error' => "SMS provider bulk: {$reason}"];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Extract a human-readable rejection reason from an AfroMessage
     * "acknowledge != success" payload. Handles every shape we've
     * actually observed:
     *
     *   {response: {errors: ["sender id invalid…"]}}        ← /api/send 200-error
     *   {response: {errors: [{description: "…"}]}}           ← older variants
     *   {response: {errors: [{message: "…"}]}}               ← bulk endpoint
     *   {response: {error: "…"}} | {response: {message: "…"}} ← occasionally
     *   {message: "…"} | {error: "…"}                        ← fall-throughs
     *
     * Returns null when the payload uses a shape we don't recognise;
     * the caller logs the full payload + dumps a snippet into the
     * error_message so we can teach this method the new shape.
     *
     * @param  array<mixed>  $data
     */
    private static function extractAfroError(array $data): ?string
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

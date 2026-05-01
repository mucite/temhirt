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
            // Walk the response shape for a human-readable reason; fall
            // through to a payload snippet if nothing expected matches
            // — much better than the old "status 200" mystery message.
            $reason = $data['response']['errors'][0]['description']
                ?? $data['response']['errors'][0]['message']
                ?? $data['response']['error']
                ?? $data['message']
                ?? $data['error']
                ?? null;

            if ($reason === null) {
                // Log the full payload so we can teach the parser the
                // shape AfroMessage is actually using here, then fall
                // back to a snippet so the principal at least sees what
                // came back.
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

            // Same broader walk + payload-snippet fallback as the
            // single-send path — see send() for the rationale.
            $reason = $data['response']['errors'][0]['description']
                ?? $data['response']['errors'][0]['message']
                ?? $data['response']['error']
                ?? $data['response']['message']
                ?? $data['message']
                ?? $data['error']
                ?? null;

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
}

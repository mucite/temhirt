<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AfroMessage implementation of the SmsGateway contract. The rest of the
 * app depends on the SmsGateway interface, so swapping providers is a
 * one-binding change in AppServiceProvider.
 */
final class AfroGateway implements SmsGateway
{
    private const ENDPOINT      = 'https://api.afromessage.com/api/send';
    private const BULK_ENDPOINT = 'https://api.afromessage.com/api/bulk_send';

    public function send(string $to, string $body, ?string $senderOverride = null): array
    {
        $apiKey = (string) config('services.sms.api_key', '');
        $sender = $senderOverride ?: (string) config('services.sms.sender', 'SCHOOL');

        try {
            // GET form is the most reliable for Unicode (Amharic) bodies.
            // The Bearer JWT already encodes the identifier — passing a
            // `from` makes AfroMessage return 401-12.
            $res = Http::withToken($apiKey)
                ->timeout(10)
                ->get(self::ENDPOINT, [
                    'sender'  => $sender,
                    'to'      => $to,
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
                    'success'     => true,
                    'providerRef' => $data['response']['message_id'] ?? null,
                ];
            }

            $reason = $data['response']['errors'][0]['description']
                ?? $data['message']
                ?? "status {$res->status()}";
            return ['success' => false, 'error' => "SMS provider: {$reason}"];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function bulkSendSameBody(array $phones, string $body, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        $phones = array_values($phones);
        if (count($phones) === 1) {
            return $this->oneAsBulk($phones[0], $body, $senderOverride);
        }
        return $this->bulkPost([
            'to'      => $phones,
            'message' => $body,
        ], $senderOverride, $campaignName, count($phones));
    }

    public function bulkSendPersonalized(array $items, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        if (count($items) === 1) {
            return $this->oneAsBulk($items[0]['phone'], $items[0]['body'], $senderOverride);
        }
        $to = array_map(fn ($i) => ['to' => $i['phone'], 'message' => $i['body']], $items);
        return $this->bulkPost(['to' => $to], $senderOverride, $campaignName, count($items));
    }

    /**
     * Single-recipient "bulk" — AfroMessage's /api/bulk_send misbehaves
     * with one entry, so we go through the proven /api/send path and
     * shape the result like a one-row campaign for the caller.
     *
     * @return array{success:bool, campaignId?:string, error?:string}
     */
    private function oneAsBulk(string $phone, string $body, ?string $senderOverride): array
    {
        $r = $this->send($phone, $body, $senderOverride);
        return [
            'success'    => $r['success'],
            'campaignId' => $r['providerRef'] ?? null,
            'error'      => $r['error'] ?? null,
        ];
    }

    /** @return array{success:bool, campaignId?:string, error?:string} */
    private function bulkPost(array $payload, ?string $senderOverride, ?string $campaignName, int $count): array
    {
        if ($count === 0) {
            return ['success' => true, 'campaignId' => null];
        }

        $apiKey = (string) config('services.sms.api_key', '');
        $sender = $senderOverride ?: (string) config('services.sms.sender', 'SCHOOL');

        // The Bearer JWT already encodes the identifier — passing a `from`
        // makes AfroMessage return 401-12.
        $body = array_merge($payload, [
            'sender'   => $sender,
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
                    'success'    => true,
                    'campaignId' => $data['response']['campaign_id'] ?? null,
                ];
            }

            $reason = $data['response']['errors'][0]['description']
                ?? $data['response']['message']
                ?? $data['message']
                ?? "status {$res->status()}";
            return ['success' => false, 'error' => "SMS provider bulk: {$reason}"];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}

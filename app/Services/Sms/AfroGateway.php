<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AfroMessage implementation of the SmsGateway contract. The rest of the
 * app depends on the SmsGateway interface, so swapping providers is a
 * one-binding change in AppServiceProvider.
 *
 * In dev mode (no SMS_API_KEY) sends are mocked: the body is logged and a
 * fake providerRef returned so the rest of the pipeline can continue.
 */
final class AfroGateway implements SmsGateway
{
    private const ENDPOINT      = 'https://api.afromessage.com/api/send';
    private const BULK_ENDPOINT = 'https://api.afromessage.com/api/bulk_send';

    public function send(string $to, string $body, ?string $senderOverride = null): array
    {
        $apiKey      = (string) config('services.sms.api_key', '');
        $sender      = $senderOverride ?: (string) config('services.sms.sender', 'SCHOOL');
        $identifier  = (string) config('services.sms.identifier_id', '');

        if ($apiKey === '' || $identifier === '') {
            Log::info('[SMS MOCK] '.$to.' — '.$body);
            return ['success' => true, 'providerRef' => 'mock_'.now()->timestamp];
        }

        try {
            // GET form is the most reliable for Unicode (Amharic) bodies.
            $res = Http::withToken($apiKey)
                ->timeout(10)
                ->get(self::ENDPOINT, [
                    'from'    => $identifier,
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
                $snippet = mb_substr(preg_replace('/\s+/', ' ', $raw), 0, 140);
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
        return $this->bulkPost([
            'to'      => array_values($phones),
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

        $apiKey      = (string) config('services.sms.api_key', '');
        $sender      = $senderOverride ?: (string) config('services.sms.sender', 'SCHOOL');
        $identifier  = (string) config('services.sms.identifier_id', '');

        if ($apiKey === '' || $identifier === '') {
            Log::info("[SMS BULK MOCK] {$count} recipients via sender={$sender}");
            return ['success' => true, 'campaignId' => 'mock_'.now()->timestamp];
        }

        $body = array_merge($payload, [
            'from'     => $identifier,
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
                $snippet = mb_substr(preg_replace('/\s+/', ' ', $res->body() ?: ''), 0, 140);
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

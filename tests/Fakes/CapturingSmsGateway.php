<?php

namespace Tests\Fakes;

use App\Services\Sms\SmsGateway;
use Illuminate\Support\Str;

/** Accepts every send and remembers what was actually handed to the gateway. */
class CapturingSmsGateway implements SmsGateway
{
    /** @var array<int, array{to:string, body:string}> */
    public array $sent = [];

    public function send(string $to, string $body, ?string $senderOverride = null): array
    {
        $this->sent[] = ['to' => $to, 'body' => $body];

        return ['success' => true, 'providerRef' => 'fake-'.Str::random(8)];
    }

    public function bulkSendSameBody(array $phones, string $body, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        foreach ($phones as $to) {
            $this->sent[] = ['to' => (string) $to, 'body' => $body];
        }

        return ['success' => true, 'campaignId' => 'fake-bulk-'.Str::random(8)];
    }

    public function bulkSendPersonalized(array $items, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        foreach ($items as $item) {
            $this->sent[] = ['to' => (string) ($item['to'] ?? ''), 'body' => (string) ($item['message'] ?? $item['body'] ?? '')];
        }

        return ['success' => true, 'campaignId' => 'fake-bulk-'.Str::random(8)];
    }

    /** The last body sent to a phone, matched on its last nine digits. */
    public function lastBodyTo(string $phone): ?string
    {
        $tail = substr(preg_replace('/\D/', '', $phone), -9);
        foreach (array_reverse($this->sent) as $msg) {
            if (str_ends_with(preg_replace('/\D/', '', $msg['to']), $tail)) {
                return $msg['body'];
            }
        }

        return null;
    }
}

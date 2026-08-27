<?php

namespace Tests;

use App\Services\Sms\SmsGateway;

/**
 * In-memory SMS gateway used by every test. Every method records its
 * arguments to a public array so tests can assert on what would have
 * been sent without hitting the SMS gateway HTTP API. The fake reports
 * success by default — tests that need to simulate a gateway failure
 * flip $shouldFail = true.
 */
class FakeSmsGateway implements SmsGateway
{
    /** @var array<int, array{kind:string, payload:array}> */
    public array $calls = [];

    public bool $shouldFail = false;

    public string $failureReason = 'simulated gateway failure';

    public function send(string $to, string $body, ?string $senderOverride = null): array
    {
        $this->calls[] = ['kind' => 'send', 'payload' => compact('to', 'body', 'senderOverride')];

        return $this->shouldFail
            ? ['success' => false, 'error' => $this->failureReason]
            : ['success' => true,  'providerRef' => 'fake-msg-'.count($this->calls)];
    }

    public function bulkSendSameBody(array $phones, string $body, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        $this->calls[] = ['kind' => 'bulkSendSameBody', 'payload' => compact('phones', 'body', 'senderOverride', 'campaignName')];

        return $this->shouldFail
            ? ['success' => false, 'error' => $this->failureReason]
            : ['success' => true,  'campaignId' => 'fake-campaign-'.count($this->calls)];
    }

    public function bulkSendPersonalized(array $items, ?string $senderOverride = null, ?string $campaignName = null): array
    {
        $this->calls[] = ['kind' => 'bulkSendPersonalized', 'payload' => compact('items', 'senderOverride', 'campaignName')];

        return $this->shouldFail
            ? ['success' => false, 'error' => $this->failureReason]
            : ['success' => true,  'campaignId' => 'fake-personalized-'.count($this->calls)];
    }

    /** Convenience: count calls of a given kind. */
    public function countOfKind(string $kind): int
    {
        return count(array_filter($this->calls, fn ($c) => $c['kind'] === $kind));
    }
}

<?php

namespace App\Services\Sms;

/**
 * SMS gateway contract. Any provider plugged into the platform implements
 * this — the rest of the app talks to this interface, not the concrete
 * vendor. Swapping providers is a single binding change in a service
 * provider; no controller, view, or template needs to know.
 */
interface SmsGateway
{
    // On failure, `error` is a short sms.error.* category for schools;
    // `providerError` is the provider's verbatim text, kept for support.

    /**
     * Send a single SMS.
     *
     * @return array{success:bool, providerRef?:string, error?:string, providerError?:string}
     */
    public function send(string $to, string $body, ?string $senderOverride = null): array;

    /**
     * Send the same body to many recipients in one call.
     *
     * @param  array<int,string>  $phones
     * @return array{success:bool, campaignId?:string, error?:string, providerError?:string}
     */
    public function bulkSendSameBody(array $phones, string $body, ?string $senderOverride = null, ?string $campaignName = null): array;

    /**
     * Send personalized bodies — one per recipient — in a single call.
     *
     * @param  array<int,array{phone:string, body:string}>  $items
     * @return array{success:bool, campaignId?:string, error?:string, providerError?:string}
     */
    public function bulkSendPersonalized(array $items, ?string $senderOverride = null, ?string $campaignName = null): array;
}

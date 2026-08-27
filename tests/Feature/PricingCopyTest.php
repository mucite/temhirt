<?php

namespace Tests\Feature;

use App\Services\BillingGate;
use Tests\TestCase;

/**
 * Plan and top-up prices are .env-driven and quoted in marketing copy,
 * legal terms, and JSON-LD. Before this guard the top-up figure was
 * hardcoded in four translation strings, so changing BILLING_TOPUP_1K_PRICE_ETB
 * silently left the public pages advertising the old number.
 */
class PricingCopyTest extends TestCase
{
    public function test_marketing_pages_quote_config_prices(): void
    {
        foreach (['/', '/am', '/school-sms-ethiopia', '/terms', '/privacy', '/dpa', '/signup', '/login'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString(':topup', $html, "unreplaced :topup placeholder on {$url}");
            $this->assertStringNotContainsString(':price', $html, "unreplaced :price placeholder on {$url}");
            $this->assertStringNotContainsString(':cap', $html, "unreplaced :cap placeholder on {$url}");
            $this->assertStringNotContainsString(':monthly', $html, "unreplaced :monthly placeholder on {$url}");
            $this->assertStringNotContainsString(':daily', $html, "unreplaced :daily placeholder on {$url}");

            // Figures that were hardcoded into translation strings before
            // the allowances moved to placeholders, and that no longer
            // match what the gate enforces. If one comes back, the public
            // page is advertising terms we won't honour.
            //
            // "1,000 / day" is deliberately NOT in this list: the daily
            // allowance is still 1,000 messages (2,000 segments at the
            // 2-segment average), so the string is current, not stale.
            foreach (['11,800', '5,000 SMS'] as $stale) {
                $this->assertStringNotContainsString($stale, $html, "stale figure '{$stale}' on {$url}");
            }
        }

        // The SMS supplier's name belongs in the legal documents, which
        // have to disclose sub-processors, and nowhere else — a school
        // has no relationship with them, and naming them on a marketing
        // page discloses the commercial arrangement for no reader benefit.
        foreach (['/', '/am', '/school-sms-ethiopia', '/signup', '/login'] as $url) {
            $this->assertStringNotContainsString(
                'AfroMessage',
                $this->get($url)->getContent(),
                "supplier named on {$url}; use the neutral \"SMS gateway\" wording",
            );
        }

        // ...and it must stay in the ones that are a compliance commitment.
        foreach (['/terms', '/dpa'] as $url) {
            $this->assertStringContainsString(
                'AfroMessage',
                $this->get($url)->getContent(),
                "sub-processor must remain named on {$url}",
            );
        }

        $html = $this->get('/')->getContent();
        $this->assertStringContainsString(
            number_format((int) config('services.billing.school_price_etb')),
            $html,
            'landing page does not quote the configured plan price',
        );
        $this->assertStringContainsString(
            number_format((int) config('services.billing.topup_1k_price_etb')),
            $html,
            'landing page does not quote the configured top-up price',
        );
        // The gates budget segments; public copy quotes the
        // message-equivalent, because "segment" is a telecoms term no
        // principal should have to learn. Assert the number a reader
        // actually sees, derived from the enforced allowance.
        $this->assertStringContainsString(
            (string) BillingGate::trialMessageAllowance(),
            $html,
            'landing page does not quote the enforced trial allowance',
        );
        $this->assertStringContainsString(
            number_format(BillingGate::monthlyMessageAllowance()),
            $html,
            'landing page does not quote the enforced monthly allowance',
        );
    }
}

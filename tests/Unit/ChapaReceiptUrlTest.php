<?php

namespace Tests\Unit;

use App\Services\ChapaService;
use PHPUnit\Framework\TestCase;

/**
 * Receipt URLs are public Chapa-hosted pages keyed on Chapa's own
 * reference (e.g. "APQ1kcaiCZi2"). The helper must build a safe URL
 * from a non-empty reference and return null when there's nothing to
 * link to.
 */
class ChapaReceiptUrlTest extends TestCase
{
    public function test_live_sub_builds_url_from_chapa_reference(): void
    {
        $this->assertSame(
            'https://chapa.link/payment-receipt/APQ1kcaiCZi2',
            ChapaService::receiptUrlFor('APQ1kcaiCZi2'),
        );
    }

    public function test_sandbox_sub_returns_the_sample_receipt_url(): void
    {
        // Sandbox refs aren't served by chapa.link/payment-receipt — they
        // 404. Demo flows must land on the docs sample so the principal
        // sees a real-looking receipt instead of a broken page.
        $this->assertSame(
            ChapaService::RECEIPT_SAMPLE_URL,
            ChapaService::receiptUrlFor('TEST-SANDBOX-REF', isSandbox: true),
        );
    }

    public function test_returns_null_for_null_or_empty(): void
    {
        $this->assertNull(ChapaService::receiptUrlFor(null));
        $this->assertNull(ChapaService::receiptUrlFor(''));
        $this->assertNull(ChapaService::receiptUrlFor(null, isSandbox: true));
    }

    public function test_live_url_encodes_unusual_characters(): void
    {
        // Chapa references are alphanumeric in practice, but the helper
        // shouldn't break if anything weird ever lands in provider_ref —
        // the path segment must be safely encoded.
        $this->assertSame(
            'https://chapa.link/payment-receipt/ref%2Fwith%20spaces',
            ChapaService::receiptUrlFor('ref/with spaces'),
        );
    }
}

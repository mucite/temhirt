<?php

namespace Tests\Unit;

use App\Services\ChapaService;
use PHPUnit\Framework\TestCase;

/**
 * Receipt URLs are public Chapa-hosted pages keyed on Chapa's own
 * reference (e.g. "APQ1kcaiCZi2"), not our merchant tx_ref. The helper
 * must refuse to build a URL from anything that doesn't look like a
 * Chapa reference — otherwise principals click "View receipt" and hit
 * a 404 at chapa.link.
 */
class ChapaReceiptUrlTest extends TestCase
{
    public function test_builds_url_for_a_chapa_reference(): void
    {
        $this->assertSame(
            'https://chapa.link/payment-receipt/APQ1kcaiCZi2',
            ChapaService::receiptUrlFor('APQ1kcaiCZi2'),
        );
    }

    public function test_returns_null_for_null_or_empty(): void
    {
        $this->assertNull(ChapaService::receiptUrlFor(null));
        $this->assertNull(ChapaService::receiptUrlFor(''));
    }

    public function test_refuses_our_merchant_tx_ref(): void
    {
        // tx_refs are generated as `tmh_<random>_<hash>`. Building a
        // chapa.link URL from one would 404 — better no link than a
        // broken one.
        $this->assertNull(ChapaService::receiptUrlFor('tmh_abc12345_def0123456ab'));
    }

    public function test_url_encodes_unusual_characters(): void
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

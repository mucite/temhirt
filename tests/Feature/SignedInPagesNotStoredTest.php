<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A signed-in page is fetched fresh every time — never shown from the browser's own copy, so what an
 * admin or principal sees is the database as it is now.
 */
class SignedInPagesNotStoredTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_signed_in_page_tells_the_browser_not_to_store_it(): void
    {
        $this->actingAsPrincipal();

        $cacheControl = (string) $this->get('/dashboard')->assertOk()->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    public function test_public_pages_keep_their_own_caching(): void
    {
        $this->assertStringNotContainsString('no-store', (string) $this->get('/login')->headers->get('Cache-Control'));
    }
}

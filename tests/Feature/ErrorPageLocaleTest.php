<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use Tests\TestCase;

/**
 * A 404 for an unknown URL is thrown before any route middleware runs, so
 * the language middleware never set the locale and Amharic visitors got
 * an English error page.
 */
class ErrorPageLocaleTest extends TestCase
{
    public function test_unknown_url_404_follows_the_amharic_language_cookie(): void
    {
        $amHeadline = trans('errors.404.headline', [], 'am');
        $this->assertNotSame(trans('errors.404.headline', [], 'en'), $amHeadline);

        $this->withCookie(AuthSchool::LANG_COOKIE, 'am')
            ->get('/this-page-does-not-exist')
            ->assertNotFound()
            ->assertSee($amHeadline);
    }

    public function test_unknown_url_404_defaults_to_english(): void
    {
        $this->get('/this-page-does-not-exist')
            ->assertNotFound()
            ->assertSee(trans('errors.404.headline', [], 'en'));
    }
}

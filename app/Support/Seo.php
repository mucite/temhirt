<?php

namespace App\Support;

/**
 * Absolute URLs for crawler-facing markup, pinned to APP_URL.
 *
 * Laravel's `url()` / `route()` helpers build from the *incoming request*
 * host and scheme, not from `config('app.url')`. That's right for links and
 * redirects — they should stay on whichever hostname the visitor arrived on
 * — but it's wrong for canonical tags, hreflang, og:url and the sitemap.
 *
 * The app is reachable on more than one hostname in production: the custom
 * domain plus the platform-assigned `*.laravel.app` deploy domain. Those
 * platform domains get discovered (Certificate Transparency logs are
 * scraped by exactly the crawlers you'd expect), and with request-derived
 * canonicals every page on that host would declare *itself* canonical.
 * The result is two complete copies of the site competing for the same
 * queries, splitting whatever authority the real domain has earned.
 *
 * Pinning to APP_URL means every host serves canonicals pointing at the one
 * real origin, so search engines consolidate onto it. Cost of a wrong
 * APP_URL is now loud (canonicals visibly point at the wrong domain) rather
 * than silent, which is the trade we want — see `php artisan seo:check`.
 */
class Seo
{
    /**
     * Canonical origin, no trailing slash. E.g. `https://temhirt.com`.
     */
    public static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /**
     * Absolute canonical URL for a path.
     *
     * The site root keeps its trailing slash (`https://temhirt.com/`) since
     * that's the form already published in hreflang and the sitemap; `/` and
     * `''` would be distinct URLs to a crawler.
     */
    public static function url(string $path = '/'): string
    {
        $path = ltrim($path, '/');

        return $path === '' ? self::base().'/' : self::base().'/'.$path;
    }

    /**
     * Same, for a named route — keeps call sites resilient to path changes
     * while still emitting the canonical host.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function route(string $name, array $parameters = []): string
    {
        return self::url(parse_url(route($name, $parameters), PHP_URL_PATH) ?: '/');
    }
}

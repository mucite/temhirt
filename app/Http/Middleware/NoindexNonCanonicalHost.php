<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keep every host that isn't the canonical one out of the index.
 *
 * The app answers on more than the custom domain: the platform-assigned
 * `*.laravel.app` deploy host resolves too, and those hostnames get
 * discovered — Certificate Transparency logs are scraped by exactly the
 * crawlers you would expect. App\Support\Seo already pins canonical,
 * hreflang, og:url and the sitemap to APP_URL so that copy points home
 * rather than at itself.
 *
 * That is a hint, not an instruction. A canonical tag is advisory and
 * Google overrides it whenever it judges a different URL the better
 * representative — which is what "Duplicate, Google chose different
 * canonical than user" in Search Console means. Two complete copies of
 * the site stay eligible, and they compete for the same queries.
 *
 * `X-Robots-Tag: noindex` is not advisory. It removes the duplicate host
 * from the index outright, while the canonical tags keep consolidating
 * whatever signal the copy had onto the real origin.
 *
 * Note the deliberate asymmetry with robots.txt: the non-canonical host
 * stays *crawlable*. A `Disallow: /` there would stop Googlebot fetching
 * the page, and a header it never fetches is a header it never obeys —
 * the URLs would sit in the index unfetched, which is the outcome we are
 * trying to avoid. Let it crawl, and let it read the noindex.
 *
 * Host only, never the port: APP_URL carries `:8000` in local
 * development while the request does not, and comparing the two would
 * mark every local page noindex.
 */
class NoindexNonCanonicalHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $canonical = parse_url((string) config('app.url'), PHP_URL_HOST);

        // An APP_URL without a parseable host is a misconfiguration, not a
        // reason to noindex the site — fail open.
        if (! is_string($canonical) || $canonical === '') {
            return $response;
        }

        if (strcasecmp($request->getHost(), $canonical) !== 0) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthSchool;
use App\Models\Session as SessionRow;
use App\Support\Seo;
use Illuminate\Http\Request;

/**
 * Public-facing landing page. Handles two responsibilities:
 *
 *   1. If the visitor has a valid `tmh_session` cookie, bounce them
 *      straight to /dashboard (the auth.school middleware handles the
 *      details once they're inside).
 *   2. Otherwise, render the marketing page — fully crawlable HTML,
 *      structured data, hreflang signals, and a clear path to signup.
 *
 * Bilingual: English is the default and lives at `/`; Amharic has its
 * own URL at `/am`. Locale is pinned by URL on the landing (not by the
 * `tmh_ui_lang` cookie) so a cookie-less crawler always gets the same
 * language for a given URL.
 */
class LandingController extends Controller
{
    /**
     * Default landing — English, matching APP_LOCALE. `/am` (separate
     * URL) serves Amharic so search engines can index each language
     * version independently.
     */
    public function index(Request $request)
    {
        if ($redirect = $this->redirectAuthed($request)) {
            return $redirect;
        }

        // Pin locale by URL on the landing — overrides cookie, so a
        // first-time visitor from Google sees the English version even
        // before the cookie is set.
        app()->setLocale('en');

        return $this->renderLanding();
    }

    public function indexAm(Request $request)
    {
        if ($redirect = $this->redirectAuthed($request)) {
            return $redirect;
        }

        app()->setLocale('am');

        return $this->renderLanding();
    }

    private function redirectAuthed(Request $request)
    {
        $sessionId = $request->cookie(AuthSchool::SESSION_COOKIE);
        if ($sessionId) {
            $session = SessionRow::find($sessionId);
            if ($session && ! $session->expires_at?->isPast()) {
                return redirect('/dashboard');
            }
        }

        return null;
    }

    /**
     * Render with caching headers that tell crawlers + CDNs the page is
     * safe to cache for short periods, varies by URL only (NOT by cookie),
     * and was last modified at deploy time.
     */
    private function renderLanding()
    {
        $response = response()->view('landing.index');

        return $response
            ->header('Cache-Control', 'public, max-age=300, s-maxage=600, must-revalidate')
            ->header('Last-Modified', gmdate('D, d M Y H:i:s', filemtime(resource_path('views/landing/index.blade.php'))).' GMT');
    }

    /**
     * Canonical list of publicly indexable URLs. Single source of truth
     * for the sitemap AND the IndexNow ping (`seo:indexnow` Artisan).
     * Format: [loc, hreflang_alternates|null, priority, changefreq].
     *
     * Excluded by design:
     *   - /login, /forgot-password, /reset-password — auth-flow only,
     *     no rankable content; including them dilutes the sitemap's
     *     signal of which pages actually matter.
     *   - /verify-phone, /two-factor, /join/* — authed or token-gated.
     *
     * Legal pages stay in. They won't rank, but Google treats sites
     * with discoverable legal pages as more trustworthy and the SEO
     * Toolkit flags them as orphaned otherwise.
     */
    public static function publicUrls(): array
    {
        $bilingualAlternates = [
            'en' => Seo::url('/'),
            'am' => Seo::url('/am'),
            'x-default' => Seo::url('/'),
        ];

        // The guide exists in both languages too — one URL each, same
        // shape as the landing pair. See GuideController.
        $guideAlternates = [
            'en' => Seo::url('/school-sms-ethiopia'),
            'am' => Seo::url('/am/school-sms-ethiopia'),
            'x-default' => Seo::url('/school-sms-ethiopia'),
        ];

        return [
            [Seo::url('/'),        $bilingualAlternates, '1.0', 'weekly'],
            [Seo::url('/am'),      $bilingualAlternates, '1.0', 'weekly'],
            [Seo::url('/school-sms-ethiopia'),    $guideAlternates, '0.8', 'monthly'],
            [Seo::url('/am/school-sms-ethiopia'), $guideAlternates, '0.8', 'monthly'],
            [Seo::url('/terms'),   null,                 '0.3', 'yearly'],
            [Seo::url('/privacy'), null,                 '0.3', 'yearly'],
            [Seo::url('/dpa'),     null,                 '0.3', 'yearly'],
        ];
    }

    /**
     * Authed-only paths. Crawl budget spent here is wasted — every one of
     * them 302s to /login, which 302s back once the crawler has no cookie.
     */
    private const DISALLOWED = [
        '/dashboard',
        '/attendance',
        '/grades',
        '/announcements',
        '/students',
        '/sms-log',
        '/settings',
        '/billing',
        '/admin',
        '/verify-phone',
        '/two-factor',
        '/join',
        '/api/',
        '/internal/',
    ];

    /**
     * /robots.txt — served from a route, not public/robots.txt, so the
     * Sitemap line comes from APP_URL like every other absolute URL we
     * emit. The static file hardcoded the production host, which silently
     * pointed staging and preview deploys at the live sitemap.
     */
    public function robots()
    {
        $lines = ['User-agent: *', 'Allow: /'];
        foreach (self::DISALLOWED as $path) {
            $lines[] = "Disallow: {$path}";
        }
        $lines[] = '';
        $lines[] = 'Sitemap: '.Seo::url('/sitemap.xml');

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * /sitemap.xml — public surface only. Each URL declares its language
     * alternates so Google/Bing crawl them as a localized cluster, not
     * accidental duplicates.
     */
    public function sitemap()
    {
        $today = now()->toDateString();
        $urls = self::publicUrls();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n";
        foreach ($urls as [$loc, $alts, $priority, $freq]) {
            $xml .= "  <url>\n";
            $xml .= "    <loc>{$loc}</loc>\n";
            $xml .= "    <lastmod>{$today}</lastmod>\n";
            $xml .= "    <changefreq>{$freq}</changefreq>\n";
            $xml .= "    <priority>{$priority}</priority>\n";
            if ($alts) {
                foreach ($alts as $lang => $href) {
                    $xml .= '    <xhtml:link rel="alternate" hreflang="'.$lang.'" href="'.$href.'"/>'."\n";
                }
            }
            $xml .= "  </url>\n";
        }
        $xml .= '</urlset>';

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}

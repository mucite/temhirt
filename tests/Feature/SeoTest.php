<?php

namespace Tests\Feature;

use App\Http\Controllers\TopicController;
use App\Http\Middleware\AuthSchool;
use App\Services\BillingGate;
use App\Support\Seo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Coverage for the public crawlable surface.
 *
 * Every assertion here guards a failure that produces no error at
 * runtime. A 404 og:image still renders a valid <meta> tag; a sitemap
 * built from a localhost APP_URL is still well-formed XML; a robots.txt
 * pointing at the wrong host still returns 200. Nothing in the app
 * notices — the only symptom is traffic that never arrives, months later.
 */
class SeoTest extends TestCase
{
    use RefreshDatabase;

    /** The card every share preview on Telegram/WhatsApp/Facebook loads. */
    public function test_og_image_exists_at_the_advertised_path(): void
    {
        $path = public_path('og-image.png');

        $this->assertFileExists($path, 'og:image and twitter:image both point here.');

        // Facebook rejects anything under 200x200 and crops off-ratio
        // images; 1200x630 is the documented 1.91:1 target.
        [$width, $height] = getimagesize($path);
        $this->assertSame(1200, $width);
        $this->assertSame(630, $height);
    }

    public function test_landing_page_carries_the_core_seo_tags(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<link rel="canonical" href="'.Seo::url('/').'">', false);
        $response->assertSee('hreflang="am"', false);
        $response->assertSee('hreflang="en"', false);
        $response->assertSee('hreflang="x-default"', false);
        $response->assertSee('name="robots" content="index,follow', false);
        // Large card, not the square 'summary' variant that crops a
        // 1.91:1 banner down to an illegible centre slice.
        $response->assertSee('name="twitter:card" content="summary_large_image"', false);
        $response->assertSee('property="og:image" content="'.Seo::url('/og-image.png').'"', false);
        $response->assertSee('application/ld+json', false);
    }

    /**
     * The app answers on more than one hostname in production — the custom
     * domain plus the platform's `*.laravel.app` deploy domain. Laravel's
     * url()/route() helpers echo whichever host the request arrived on, so
     * without App\Support\Seo the deploy domain would serve pages declaring
     * *themselves* canonical: a second full copy of the site competing with
     * the real one. Every crawler-facing URL must name the real origin no
     * matter who served the request.
     */
    public function test_canonical_urls_ignore_the_request_host(): void
    {
        config(['app.url' => 'https://temhirt.com']);

        foreach (['/', '/am', '/school-sms-ethiopia', '/terms'] as $path) {
            $response = $this->get('https://preview-abc123.laravel.app'.$path);

            $response->assertOk();
            $response->assertSee('rel="canonical" href="https://temhirt.com', false);
            $response->assertSee('property="og:url" content="https://temhirt.com', false);
            $response->assertDontSee('rel="canonical" href="https://preview-abc123.laravel.app', false);
            $response->assertDontSee('property="og:url" content="https://preview-abc123.laravel.app', false);
        }

        // Same for the two machine-readable surfaces.
        $this->get('https://preview-abc123.laravel.app/sitemap.xml')
            ->assertSee('<loc>https://temhirt.com/</loc>', false)
            ->assertDontSee('preview-abc123.laravel.app', false);

        $this->get('https://preview-abc123.laravel.app/robots.txt')
            ->assertSee('Sitemap: https://temhirt.com/sitemap.xml', false)
            ->assertDontSee('preview-abc123.laravel.app', false);
    }

    public function test_landing_pages_declare_their_own_language(): void
    {
        $this->get('/')->assertSee('<html lang="en">', false);
        $this->get('/am')->assertSee('<html lang="am">', false);
    }

    /**
     * `/en` was the English landing before English became the default at
     * `/`. Google has it indexed, so it must 301 rather than 404 — a
     * redirect passes the ranking signals on to the new canonical URL.
     */
    public function test_legacy_en_url_redirects_permanently_to_the_root(): void
    {
        $this->get('/en')->assertStatus(301)->assertRedirect('/');
    }

    /**
     * Regression guard: signup and login used to ship hardcoded English
     * descriptions on an Amharic-first site, and no social tags at all.
     * They still need real meta for link previews — Telegram and WhatsApp
     * are where these URLs actually get shared — even though they are no
     * longer indexable.
     */
    public function test_auth_pages_carry_localized_meta_and_social_tags(): void
    {
        // The signup description quotes the enforced trial allowance via a
        // :cap placeholder, so the expectation has to render the same
        // replacements the view passes.
        $replace = ['cap' => BillingGate::trialMessageAllowance()];

        foreach (['/signup' => 'auth.signup.meta.description', '/login' => 'auth.login.meta.description'] as $path => $key) {
            $response = $this->get($path);

            $response->assertOk();
            $response->assertSee('property="og:image"', false);
            $response->assertSee('name="twitter:card" content="summary_large_image"', false);
            $response->assertSee('name="description" content="'.e(__($key, $replace)).'"', false);
        }
    }

    /**
     * Auth-flow pages are near-identical shells with nothing to rank.
     * Google was indexing them, clustering them as duplicates, and picking
     * its own canonical — which is what "Duplicate, Google chose different
     * canonical than user" in Search Console was reporting. noindex,follow
     * takes them out of the cluster and keeps the outbound links live.
     *
     * A canonical tag alongside noindex is a contradictory signal, so these
     * pages must not carry one.
     */
    public function test_auth_flow_pages_are_noindex_and_carry_no_canonical(): void
    {
        foreach (['/login', '/signup', '/forgot-password'] as $path) {
            $response = $this->get($path);

            $response->assertOk();
            $response->assertSee('name="robots" content="noindex,follow"', false);
            $response->assertDontSee('rel="canonical"', false);
        }
    }

    /**
     * The keyword slug has to keep returning 200 — Google has it indexed —
     * but as an article, not the signup form it used to serve.
     */
    public function test_guide_page_serves_content_and_links_to_signup(): void
    {
        $response = $this->get('/school-sms-ethiopia');

        $response->assertOk();
        $response->assertSee(e(__('guide.h1')), false);
        $response->assertSee('<link rel="canonical" href="'.Seo::route('guide.schoolSms').'">', false);
        // Indexable, unlike the form that used to live here.
        $response->assertDontSee('noindex', false);
        // FAQ answers are on the page and mirrored into structured data.
        $response->assertSee(e(__('guide.faq.q1')), false);
        $response->assertSee('"@type":"FAQPage"', false);
        // The conversion path out of the article.
        $response->assertSee('href="'.route('register').'"', false);
    }

    /**
     * The guide now has one URL per language, like the landing page.
     *
     * It used to be a single URL picking its language from the
     * `tmh_ui_lang` cookie. A cookie-less crawler therefore always got
     * English, and the canonical always pointed at the English URL, so
     * the finished Amharic translation had no indexable surface at all
     * on a site whose search impressions are 86% Ethiopian.
     */
    public function test_guide_page_has_one_url_per_language(): void
    {
        $this->get('/school-sms-ethiopia')
            ->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee(e(__('guide.h1', [], 'en')), false);

        $this->get('/am/school-sms-ethiopia')
            ->assertOk()
            ->assertSee('<html lang="am">', false)
            ->assertSee(e(__('guide.h1', [], 'am')), false);
    }

    /**
     * The Amharic guide's home links and breadcrumb stay in the Amharic
     * cluster instead of handing every internal link to the English page.
     */
    public function test_amharic_guide_links_home_to_amharic_landing(): void
    {
        $html = $this->get('/am/school-sms-ethiopia')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.route('home.am').'"', $html);
        $this->assertStringNotContainsString('href="'.route('home').'"', $html);
        $this->assertStringContainsString('"item":"'.Seo::url('/am').'"', $html);
    }

    /**
     * Locale is pinned by URL, not by cookie — the whole point. If the
     * cookie could still flip the language, one URL would serve two
     * languages depending on who asked and the hreflang pair would be a
     * false claim that Google discards.
     */
    public function test_guide_page_locale_is_pinned_by_url_not_cookie(): void
    {
        $this->withUnencryptedCookie(AuthSchool::LANG_COOKIE, 'am')
            ->get('/school-sms-ethiopia')
            ->assertSee('<html lang="en">', false);

        $this->withUnencryptedCookie(AuthSchool::LANG_COOKIE, 'en')
            ->get('/am/school-sms-ethiopia')
            ->assertSee('<html lang="am">', false);
    }

    /**
     * Each guide URL self-canonicalizes and names the other as its
     * alternate, and both are in the sitemap.
     */
    public function test_guide_pages_declare_the_language_pair(): void
    {
        $en = Seo::url('/school-sms-ethiopia');
        $am = Seo::url('/am/school-sms-ethiopia');

        foreach ([$en => '/school-sms-ethiopia', $am => '/am/school-sms-ethiopia'] as $canonical => $path) {
            $response = $this->get($path);
            $response->assertSee('<link rel="canonical" href="'.$canonical.'">', false);
            $response->assertSee('hreflang="en" href="'.$en.'"', false);
            $response->assertSee('hreflang="am" href="'.$am.'"', false);
            $response->assertSee('hreflang="x-default" href="'.$en.'"', false);
        }

        $sitemap = $this->get('/sitemap.xml')->getContent();
        $this->assertStringContainsString('<loc>'.$en.'</loc>', $sitemap);
        $this->assertStringContainsString('<loc>'.$am.'</loc>', $sitemap);
    }

    /**
     * The guide was reachable only from the sitemap — nothing on the site
     * linked to it. Both landing locales now link it, each to the guide
     * in the language the reader is already reading.
     */
    public function test_landing_pages_link_to_the_guide_in_their_own_language(): void
    {
        $this->get('/')->assertSee('href="'.route('guide.schoolSms').'"', false);
        $this->get('/am')->assertSee('href="'.route('guide.schoolSms.am').'"', false);
    }

    public function test_legal_pages_get_descriptions_and_a_single_x_default(): void
    {
        foreach (['/terms' => 'legal.terms', '/privacy' => 'legal.privacy', '/dpa' => 'legal.dpa'] as $path => $key) {
            $response = $this->get($path);

            $response->assertOk();
            // One URL serves both languages, so x-default is the only
            // honest hreflang — a per-language pair on one href would be
            // a contradiction Google discards.
            $response->assertSee('hreflang="x-default"', false);
            $response->assertDontSee('hreflang="am"', false);
            $response->assertDontSee('hreflang="en"', false);
            // Description must be real prose, not the title echoed back.
            $response->assertDontSee('name="description" content="'.e(__($key.'.title')).' — ', false);
        }
    }

    /**
     * The platform deploy host serves the same app on a different
     * hostname. Canonical tags point its copy at APP_URL, but a canonical
     * is advisory — Search Console's "Duplicate, Google chose different
     * canonical than user" is what it looks like when Google declines the
     * hint. X-Robots-Tag is not advisory.
     */
    public function test_non_canonical_host_is_noindexed(): void
    {
        $canonical = parse_url((string) config('app.url'), PHP_URL_HOST);

        $this->get('/')->assertHeaderMissing('X-Robots-Tag');

        $this->get('http://temhirt-main-abc123.laravel.app/')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertNotSame('temhirt-main-abc123.laravel.app', $canonical);
    }

    /**
     * The duplicate host must stay crawlable. A Disallow there would stop
     * Googlebot fetching the page, and a noindex header it never fetches
     * is one it never obeys — the URLs would sit in the index unfetched.
     */
    public function test_non_canonical_host_still_serves_a_crawlable_robots_txt(): void
    {
        $robots = $this->get('http://temhirt-main-abc123.laravel.app/robots.txt');

        $robots->assertOk();
        $robots->assertSee('Allow: /', false);
        $robots->assertDontSee("Disallow: /\n", false);
    }

    public function test_robots_txt_comes_from_the_route_and_uses_app_url(): void
    {
        $this->assertFileDoesNotExist(
            public_path('robots.txt'),
            'A static file in public/ is served by the web server before Laravel routing and would shadow the route.'
        );

        $response = $this->get('/robots.txt');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $response->assertSee('Sitemap: '.Seo::url('/sitemap.xml'), false);
        $response->assertSee('Disallow: /dashboard', false);
        $response->assertSee('Disallow: /settings', false);
        $response->assertSee('Disallow: /api/', false);
    }

    public function test_sitemap_lists_every_public_url_and_nothing_authed(): void
    {
        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

        // Root keeps its trailing slash — the bare origin and the origin
        // plus '/' would be separate URLs to a crawler.
        $response->assertSee('<loc>'.Seo::url('/').'</loc>', false);

        foreach (['/am', '/school-sms-ethiopia', '/terms', '/privacy', '/dpa'] as $path) {
            $response->assertSee('<loc>'.Seo::url($path).'</loc>', false);
        }

        $response->assertDontSee('/dashboard', false);
        $response->assertDontSee('/two-factor', false);

        // Well-formed, not just string-matched.
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml, 'sitemap.xml must parse as XML.');
    }

    public function test_seo_check_flags_a_localhost_app_url_in_production(): void
    {
        config(['app.url' => 'http://localhost:8000', 'app.env' => 'production']);
        $this->app['env'] = 'production';

        $this->artisan('seo:check')->assertExitCode(1);
    }

    public function test_seo_check_passes_on_a_fully_configured_prod_env(): void
    {
        config([
            'app.url' => 'https://temhirt.com',
            'services.seo.indexnow_key' => str_repeat('a', 32),
        ]);
        $this->app['env'] = 'production';

        $this->artisan('seo:check')->assertExitCode(0);
    }

    /**
     * Every topic page exists in both languages, pins its locale by URL,
     * declares the pair, carries FAQ data, and is in the sitemap.
     */
    public function test_topic_pages_declare_the_language_pair(): void
    {
        $sitemap = $this->get('/sitemap.xml')->getContent();

        foreach (TopicController::PAGES as $slug => $page) {
            $en = Seo::url("/{$slug}");
            $am = Seo::url("/am/{$slug}");

            foreach (['en' => [$en, "/{$slug}"], 'am' => [$am, "/am/{$slug}"]] as $lang => [$canonical, $path]) {
                $response = $this->get($path)->assertOk();
                $response->assertSee('<html lang="'.$lang.'">', false);
                $response->assertSee(e(__("topic.{$page['key']}.h1", [], $lang)), false);
                $response->assertSee('<link rel="canonical" href="'.$canonical.'">', false);
                $response->assertSee('hreflang="en" href="'.$en.'"', false);
                $response->assertSee('hreflang="am" href="'.$am.'"', false);
                $response->assertSee('"@type":"FAQPage"', false);
                $response->assertSee('href="'.route('register').'"', false);
                $response->assertDontSee('noindex', false);
            }

            $this->assertStringContainsString('<loc>'.$en.'</loc>', $sitemap);
            $this->assertStringContainsString('<loc>'.$am.'</loc>', $sitemap);
        }
    }

    /**
     * Each topic page is linked from the landing page in the reader's own
     * language — a page only the sitemap knows about gets no link equity.
     */
    public function test_landing_pages_link_to_every_topic_page_in_their_own_language(): void
    {
        foreach (array_keys(TopicController::PAGES) as $slug) {
            $this->get('/')->assertSee('href="'.route("topic.{$slug}").'"', false);
            $this->get('/am')->assertSee('href="'.route("topic.{$slug}.am").'"', false);
        }
    }
}

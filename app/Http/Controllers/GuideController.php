<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * The "School SMS in Ethiopia" reference page.
 *
 * The Amharic translation of this page has always existed — all 96
 * `guide.*` keys are translated — but it had no URL. The page served
 * both languages from the `tmh_ui_lang` cookie, so a cookie-less
 * crawler always got English and the canonical always pointed at the
 * English URL. ~1,600 words of finished Amharic content were therefore
 * invisible to search, on a site whose search traffic is 86% Ethiopian.
 *
 * So the page now works like the landing page: one URL per language,
 * locale pinned by URL rather than by cookie, each declaring the other
 * as its hreflang alternate. Same reasoning as LandingController —
 * a crawler with no cookie must get the same language every time for
 * a given URL, or the annotation is a false claim and Google drops it.
 */
class GuideController extends Controller
{
    public function schoolSms(Request $request)
    {
        return $this->render('en');
    }

    public function schoolSmsAm(Request $request)
    {
        return $this->render('am');
    }

    /**
     * Pin the locale by URL — overrides whatever GuestUiLang set from
     * the cookie — then render with the same crawler/CDN caching headers
     * the landing page uses.
     */
    private function render(string $locale)
    {
        app()->setLocale($locale);

        return response()
            ->view('marketing.school-sms')
            ->header('Cache-Control', 'public, max-age=300, s-maxage=600, must-revalidate')
            ->header('Last-Modified', gmdate('D, d M Y H:i:s', filemtime(resource_path('views/marketing/school-sms.blade.php'))).' GMT');
    }
}

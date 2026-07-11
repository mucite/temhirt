<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets app locale + view-shares uiLang for *guest* pages (login, signup).
 * The authed equivalent lives inside AuthSchool.
 */
class GuestUiLang
{
    public function handle(Request $request, Closure $next): Response
    {
        $lang = in_array($request->cookie(AuthSchool::LANG_COOKIE), ['am', 'en'], true)
            ? $request->cookie(AuthSchool::LANG_COOKIE)
            : AuthSchool::defaultUiLang();
        app()->setLocale($lang);
        view()->share('uiLang', $lang);

        return $next($request);
    }
}

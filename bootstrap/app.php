<?php

use App\Http\Middleware\AdminStaff;
use App\Http\Middleware\AuthSchool;
use App\Http\Middleware\GuestUiLang;
use App\Http\Middleware\NoindexNonCanonicalHost;
use App\Http\Middleware\Principal;
use App\Http\Middleware\RedirectIfAuthSchool;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SuperAdmin;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {

        // Our session check runs before any throttle. Laravel sorts route middleware by a priority list
        // in which ThrottleRequests must precede SubstituteBindings — the last entry of the web group —
        // so a throttle declared after auth.school was moved ahead of it, ran before `me` existed, and
        // every limit fell back to the IP: one counter for a whole school's router. Listing AuthSchool
        // just before ThrottleRequests keeps it first, so limits can key on the person acting.
        $middleware->prependToPriorityList(
            ThrottleRequests::class,
            AuthSchool::class,
        );

        // Custom middleware aliases (`->middleware('auth.school')` etc.)
        // `guest` overrides Laravel's default — we don't use Laravel's Auth
        // facade, so its built-in `guest` would never redirect logged-in users.
        $middleware->alias([
            'auth.school' => AuthSchool::class,
            'principal' => Principal::class,
            'super.admin' => SuperAdmin::class,
            'admin.staff' => AdminStaff::class,
            'guest.lang' => GuestUiLang::class,
            'guest' => RedirectIfAuthSchool::class,
        ]);

        // Run guest-language middleware on every web request so locale
        // is set before any view renders, including login/signup. Security
        // headers run on every web response (HSTS in prod + nosniff +
        // SAMEORIGIN + strict-origin referrer).
        $middleware->web(append: [
            GuestUiLang::class,
            SecurityHeaders::class,
            // Keeps the platform deploy host out of the index while the
            // canonical tags point its copy back at APP_URL.
            NoindexNonCanonicalHost::class,
        ]);

        // ── CSRF exclusions ──────────────────────────────────────
        // Chapa POSTs to /api/webhooks/chapa with no Laravel session,
        // so it can't carry an XSRF token. We verify with HMAC instead.
        $middleware->validateCsrfTokens(except: [
            'api/webhooks/*',
        ]);

        // ── Trusted proxies (cPanel + Engintron, Cloudflare, Vercel) ──
        // Trust X-Forwarded-* headers so URLs render https:// in prod
        // and `secure` cookies actually get set behind a TLS terminator.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_AWS_ELB
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Error pages in the visitor's language. GuestUiLang runs after
        // CSRF (so a 419 renders before it) and an unknown URL 404s before
        // any route middleware — both used to render in English. Read the
        // language cookie here, decrypting it if EncryptCookies hasn't run
        // yet, then fall through to the normal error page.
        $exceptions->render(function (Throwable $e, Request $request) {
            $raw = $request->cookie(AuthSchool::LANG_COOKIE);
            if (is_string($raw) && ! in_array($raw, ['am', 'en'], true)) {
                try {
                    $raw = CookieValuePrefix::remove(Crypt::decryptString($raw));
                } catch (Throwable) {
                    $raw = null;
                }
            }
            $lang = in_array($raw, ['am', 'en'], true) ? $raw : AuthSchool::defaultUiLang();
            app()->setLocale($lang);
            view()->share('uiLang', $lang);

            return null;
        });

        // Never include passwords in flash data (would leak via "old" inputs).
        $exceptions->dontFlash([
            'current_password',
            'new_password',
            'password',
        ]);
    })->create();

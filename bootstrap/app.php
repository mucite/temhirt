<?php

use App\Http\Middleware\AdminStaff;
use App\Http\Middleware\AuthSchool;
use App\Http\Middleware\GuestUiLang;
use App\Http\Middleware\NoindexNonCanonicalHost;
use App\Http\Middleware\Principal;
use App\Http\Middleware\RedirectIfAuthSchool;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SuperAdmin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {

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
        // Never include passwords in flash data (would leak via "old" inputs).
        $exceptions->dontFlash([
            'current_password',
            'new_password',
            'password',
        ]);
    })->create();

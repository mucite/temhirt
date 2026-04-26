<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security response headers — set on every web response.
 *
 *   - HSTS in production tells browsers to refuse plaintext for a year,
 *     including subdomains. Once a browser sees this header, it pins
 *     HTTPS — even if a user types `http://` later. Only emitted in
 *     production so local development on http://127.0.0.1 stays usable.
 *   - X-Content-Type-Options: nosniff stops MIME-sniffing-based XSS.
 *   - X-Frame-Options: SAMEORIGIN keeps the app out of foreign iframes.
 *   - Referrer-Policy: strict-origin-when-cross-origin avoids leaking
 *     full URLs to outbound links (e.g., to chapa.co).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // HSTS only over HTTPS, only in production.
        if (app()->environment('production') && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // Permissions-Policy disables features the app doesn't use, so
        // a future XSS can't quietly turn on the camera or geolocation.
        $response->headers->set(
            'Permissions-Policy',
            'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()'
        );

        // Content Security Policy — conservative same-origin baseline
        // plus the specific external origins the app actually loads
        // (Google Fonts, Chapa checkout).
        //
        // 'unsafe-inline' is required because we have inline <script>
        // setup (theme bootstrap) and inline <style> blocks in legal
        // pages.
        //
        // 'unsafe-eval' is required because Alpine.js evaluates every
        // x-data / x-show / @click expression via `new Function()`,
        // which CSP classifies as eval. Without it Alpine throws on
        // every page and dropdowns silently break.
        //
        // Both can be removed by moving to a nonce-based CSP + Alpine's
        // CSP build (@alpinejs/csp), which is a bigger refactor —
        // every x-data block has to be hoisted into Alpine.data().
        $csp = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
            "font-src 'self' https://fonts.gstatic.com data:",
            "img-src 'self' data: https:",
            "connect-src 'self' https://api.chapa.co",
            "form-action 'self' https://checkout.chapa.co",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "upgrade-insecure-requests",
        ]);
        $response->headers->set('Content-Security-Policy', $csp);

        return $response;
    }
}

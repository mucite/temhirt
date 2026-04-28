<?php

namespace App\Http\Middleware;

use App\Models\Session as SessionRow;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replaces Laravel's default `guest` middleware. Our auth doesn't go through
 * Laravel's Auth facade — it's a custom `tmh_session` cookie + sessions row.
 * So we have to check that ourselves to keep already-signed-in users away
 * from /login, /school-sms-ethiopia, /forgot-password, etc.
 */
class RedirectIfAuthSchool
{
    public function handle(Request $request, Closure $next): Response
    {
        $sessionId = $request->cookie(AuthSchool::SESSION_COOKIE);
        if ($sessionId) {
            $session = SessionRow::find($sessionId);
            if ($session && ! $session->expires_at?->isPast()) {
                return redirect('/dashboard');
            }
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Allow either platform-admin role through — super-admin OR sales.
 * Runs AFTER AuthSchool (which short-circuits tenant scoping for both
 * via handleAdminStaff). Used for /admin/* routes that sales legitimately
 * needs (school list, create, approve KYC, sandbox toggle). Routes that
 * are super-admin-only (sender writes, suspension, top-ups, plan extensions,
 * deletion, queue dashboard) keep the SuperAdmin middleware on top.
 */
class AdminStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $me = $request->attributes->get('me');
        if (! $me || ! $me->isAdminStaff()) {
            abort(403, 'Admin access required');
        }

        return $next($request);
    }
}

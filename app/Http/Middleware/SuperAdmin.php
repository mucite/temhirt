<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restrict route to platform super-admins. Runs AFTER AuthSchool, which
 * has already short-circuited tenant scoping for super-admins. This is
 * just the role gate on /admin/* — defense in depth (route group + this
 * middleware + the role check itself in AuthSchool::handleSuperAdmin).
 */
class SuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $me = $request->attributes->get('me');
        if (! $me || ! $me->isSuperAdmin()) {
            abort(403, 'Super-admin access required');
        }

        return $next($request);
    }
}

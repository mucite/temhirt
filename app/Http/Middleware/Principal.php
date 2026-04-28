<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Restrict route to principal/admin roles. Runs after AuthSchool. */
class Principal
{
    public function handle(Request $request, Closure $next): Response
    {
        $me = $request->attributes->get('me');
        if (! $me || ! $me->isPrincipal()) {
            abort(403, 'Principal access required');
        }

        return $next($request);
    }
}

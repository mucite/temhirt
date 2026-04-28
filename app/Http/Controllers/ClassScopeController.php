<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthSchool;
use Illuminate\Http\Request;

class ClassScopeController extends Controller
{
    public function set(Request $request)
    {
        $data = $request->validate(['class_id' => 'required|string']);

        // Server-side validation: the user must have access to the class.
        $available = $request->attributes->get('availableClasses');
        if (! $available->firstWhere('id', $data['class_id'])) {
            abort(403);
        }

        $cookie = cookie(
            AuthSchool::CLASS_COOKIE,
            $data['class_id'],
            60 * 24 * 365,
            '/', null,
            secure: app()->environment('production'),
            httpOnly: true,
            sameSite: 'lax',
        );

        return back()->withCookie($cookie);
    }
}

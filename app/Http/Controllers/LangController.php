<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthSchool;
use Illuminate\Http\Request;

class LangController extends Controller
{
    public function set(Request $request)
    {
        $request->validate(['lang' => 'required|in:am,en']);
        $cookie = cookie(
            AuthSchool::LANG_COOKIE,
            $request->input('lang'),
            60 * 24 * 365,    // 1 year
            '/', null,
            secure: app()->environment('production'),
            httpOnly: true,
            sameSite: 'lax',
        );

        return back()->withCookie($cookie);
    }
}

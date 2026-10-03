<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\PasswordAttemptLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * Super-admin's own account: name + password. Email change is intentionally
 * NOT exposed here — the super-admin email is also the platform's emergency
 * recovery anchor. If you need to change it, do it via tinker after careful
 * review.
 */
class AccountController extends Controller
{
    public function show(Request $request)
    {
        return view('admin.account');
    }

    public function update(Request $request)
    {
        $me = $request->attributes->get('me');

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'current_password' => 'nullable|string',
            // `confirmed` pairs with `new_password_confirmation` field —
            // typo protection so a single mistype on the change-password
            // form can't lock the super-admin out.
            'new_password' => ['nullable', 'string', 'confirmed', Password::defaults()],
        ]);

        $patch = ['name' => $data['name']];

        if (! empty($data['new_password'])) {
            if (($wait = PasswordAttemptLimiter::lockoutSeconds('admin-acct', $me->email)) !== null) {
                return back()->with('error', __('auth.login.lockedOut', ['minutes' => max(1, (int) ceil($wait / 60))]));
            }
            if (! $data['current_password'] || ! Hash::check($data['current_password'], $me->password_hash)) {
                PasswordAttemptLimiter::hit('admin-acct', $me->email);

                return back()->with('error', __('set.account.wrongPw'));
            }
            PasswordAttemptLimiter::clear('admin-acct', $me->email);
            if (Hash::check($data['new_password'], $me->password_hash)) {
                return back()->with('error', __('set.account.pwSame'));
            }
            $patch['password_hash'] = Hash::make($data['new_password']);
        }

        // Eloquent save() so future encrypted casts (if any get added to
        // these columns later) apply. Mass builder ->update would skip them.
        $fresh = User::find($me->id);
        foreach ($patch as $k => $v) {
            $fresh->{$k} = $v;
        }
        $fresh->save();

        return back()->with('toast', __('common.saved'));
    }
}

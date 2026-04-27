<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthSchool;
use App\Models\Invite;
use App\Models\PasswordResetToken;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\User;
use App\Models\SchoolClass;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    /** ── Login ────────────────────────────────────────── */
    public function login(Request $request)
    {
        $data = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', strtolower($data['email']))->first();
        if (! $user || ! Hash::check($data['password'], $user->password_hash)) {
            return back()->with('error', __('auth.login.invalid'))->withInput();
        }
        if ($user->deactivated_at !== null) {
            return back()->with('error', __('auth.login.deactivated'))->withInput();
        }

        $next = $request->input('next', '/dashboard');

        // 2FA gate: if the user has TOTP enrolled, defer session creation
        // and bounce them through the second-factor challenge. Cache holds
        // the pending state for 5 minutes (long enough to fish out the
        // phone, short enough that an interrupted login expires safely).
        if ($user->hasTotpEnabled()) {
            \App\Http\Controllers\TwoFactorController::startPending($request, $user, $next);
            return redirect()->route('two-factor.challenge');
        }

        return $this->beginSession($user, $next);
    }

    /**
     * Public wrapper used by TwoFactorController to finalize a session
     * after the second factor passes. Visibility is `public` deliberately
     * — we don't want the TFA controller to reach into a private method.
     */
    public function beginSessionPublic(User $user, string $redirectTo)
    {
        return $this->beginSession($user, $redirectTo);
    }

    /** ── Signup ────────────────────────────────────────── */
    public function register(Request $request)
    {
        // Pre-normalize the two phone numbers so the validator accepts any
        // reasonable Ethiopian shape (0911..., 911..., +251 911...).
        foreach (['school_phone', 'principal_phone'] as $field) {
            if ($raw = $request->input($field)) {
                $n = \App\Support\EthiopianPhone::normalize($raw);
                if ($n) $request->merge([$field => $n]);
            }
        }

        $data = $request->validate([
            'school_name'     => 'required|string|max:255',
            'school_phone'    => 'required|regex:/^0\d{9}$/',
            'license_number'  => 'required|string|max:64',
            'region'          => 'required|in:'.implode(',', self::REGIONS),
            'city'            => 'required|string|max:64',
            'principal_name'  => 'required|string|max:255',
            'principal_phone' => 'required|regex:/^0\d{9}$/',
            'email'           => 'required|email|max:320',
            'password'        => ['required', 'string', Password::defaults()],
        ]);

        if (User::where('email', strtolower($data['email']))->exists()) {
            return back()->with('error', __('auth.signup.emailTaken'))->withInput();
        }

        $user = DB::transaction(function () use ($data) {
            $school = School::create([
                'id'             => (string) Str::uuid(),
                'name'           => $data['school_name'],
                'phone'          => $data['school_phone'],
                'license_number' => $data['license_number'],
                'region'         => $data['region'],
                'city'           => $data['city'],
                // school_type intentionally omitted at signup — adds form
                // friction without driving onboarding decisions. Captured
                // post-hoc by platform admin during KYC review if needed.
                'kyc_status'     => 'pending',
                // sms_sender intentionally omitted — new schools use the
                // platform sender until/unless they register their own.
                'plan'           => 'trial',
                'trial_ends_at'  => now()->addDays(14),
            ]);

            return User::create([
                'id'            => (string) Str::uuid(),
                'school_id'     => $school->id,
                'name'          => $data['principal_name'],
                'email'         => strtolower($data['email']),
                'phone'         => $data['principal_phone'],
                'password_hash' => Hash::make($data['password']),
                'role'          => 'principal',
            ]);
        });

        // Real-time alert to the platform admin so a salesperson-driven
        // signup doesn't sit unverified for a day. Sent from the
        // platform-admin school context (TenantContext::runWithout) so
        // it bills platform side, not the new school. Failures are
        // swallowed — the signup itself must not depend on alerting
        // working (e.g., quiet-hour or AfroMessage outage).
        $this->notifyAdminOfSignup($user);

        // Land on phone verification (OTP) instead of the dashboard. The
        // ?send=1 flag tells the verify page to fire the SMS on first GET
        // so the user doesn't have to click a "send code" button first.
        return $this->beginSession($user, '/verify-phone?send=1');
    }

    /**
     * Page the founder when a school signs up with KYC pending. Best
     * effort — a delivery failure must not break the signup flow.
     */
    private function notifyAdminOfSignup(User $newPrincipal): void
    {
        $adminPhone = (string) config('services.support.phone', '');
        if ($adminPhone === '') return;

        try {
            \App\Support\TenantContext::runWithout(function () use ($adminPhone, $newPrincipal) {
                app(\App\Services\SmsService::class)->send(
                    'platform-admin',
                    'Platform Admin',
                    $adminPhone,
                    'admin_new_signup',
                    [
                        'schoolName'    => $newPrincipal->school?->name ?? 'New school',
                        'principalName' => $newPrincipal->name,
                        'phone'         => $newPrincipal->phone,
                    ],
                    'en',
                    $newPrincipal->school_id,
                    null,
                );
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[ADMIN ALERT] failed', ['err' => $e->getMessage()]);
        }
    }

    /**
     * Ethiopian regions (FDRE 2024). Order is intentional, not alphabetical:
     * top 7 = where private K-8 schools (the wedge) actually concentrate;
     * bottom 7 = pastoralist + frontier regions where private schools exist
     * but are sparse. A signup user from Hawassa shouldn't have to scroll
     * past Benishangul-Gumuz to find Sidama.
     */
    public const REGIONS = [
        // Where the wedge lives
        'Addis Ababa',
        'Oromia',
        'Amhara',
        'Sidama',
        'Tigray',
        'Dire Dawa',
        'Harari',
        // Smaller / newer / frontier — kept for completeness, not exclusion
        'South Ethiopia',
        'Central Ethiopia',
        'South West Ethiopia',
        'Afar',
        'Benishangul-Gumuz',
        'Gambela',
        'Somali',
    ];

    /** ── Logout ────────────────────────────────────────── */
    public function logout(Request $request)
    {
        $sessionId = $request->cookie(AuthSchool::SESSION_COOKIE);
        if ($sessionId) {
            SessionRow::where('id', $sessionId)->delete();
        }
        return redirect()->route('login')
            ->withCookie(cookie()->forget(AuthSchool::SESSION_COOKIE));
    }

    /** ── Forgot password ───────────────────────────────── */
    public function showForgot()        { return view('auth.forgot-password'); }

    public function sendReset(Request $request, SmsService $sms)
    {
        $data = $request->validate(['email' => 'required|email']);
        $user = User::with('school')->where('email', strtolower($data['email']))->first();

        // Always pretend success — no account enumeration.
        if ($user && $user->school) {
            $phone = $user->phone ?? $user->school->phone;
            if ($phone) {
                $token = Str::random(48);
                PasswordResetToken::create([
                    'id'         => $token,
                    'user_id'    => $user->id,
                    'expires_at' => now()->addMinutes(30),
                ]);

                $sms->send(
                    $user->school_id,
                    $user->name,
                    $phone,
                    'password_reset',
                    [
                        'name'       => explode(' ', $user->name)[0] ?? $user->name,
                        'code'       => strtoupper(substr($token, 0, 8)),
                        'schoolName' => $user->school->name,
                    ],
                    'am',
                    $user->id,
                    $user->id,
                );

                if (! env('SMS_API_KEY') && ! env('AFRO_SMS_API_KEY')) {
                    \Log::info('[RESET LINK] '.url('/reset-password/'.$token));
                }
            }
        }

        return back()->with('toast', __('auth.forgot.sentToast'));
    }

    /** ── Reset password ────────────────────────────────── */
    public function showReset(string $token)
    {
        $row = PasswordResetToken::where('id', $token)->with('user')->first();
        $invalid = null;
        if (! $row) {
            return view('auth.reset-password', ['result' => null, 'token' => $token]);
        }
        if ($row->used_at)            $invalid = 'used';
        elseif ($row->expires_at->isPast()) $invalid = 'expired';

        return view('auth.reset-password', [
            'result'  => $invalid ? ['invalid' => $invalid] : ['name' => $row->user->name, 'email' => $row->user->email],
            'token'   => $token,
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token'        => 'required|string',
            'new_password' => ['required', 'string', Password::defaults()],
        ]);

        $row = PasswordResetToken::where('id', $data['token'])->first();
        if (! $row || $row->used_at || $row->expires_at->isPast()) {
            return back()->with('error', __('auth.reset.linkInvalid'));
        }

        DB::transaction(function () use ($row, $data) {
            User::where('id', $row->user_id)->update(['password_hash' => Hash::make($data['new_password'])]);
            $row->update(['used_at' => now()]);
            // Revoke all sessions for the user.
            SessionRow::where('user_id', $row->user_id)->delete();
        });

        $user = User::find($row->user_id);
        return $this->beginSession($user, '/dashboard');
    }

    /** ── Accept teacher invite ─────────────────────────── */
    public function showJoin(string $token)
    {
        $row = Invite::with('school')
            ->where('id', $token)
            ->whereNull('accepted_at')
            ->whereNull('cancelled_at')
            ->first();

        if (! $row) {
            return view('auth.join-invalid');
        }
        if ($row->expires_at->isPast()) {
            return view('auth.join-expired', ['expiresAt' => $row->expires_at]);
        }

        return view('auth.join', [
            'token'      => $token,
            'name'       => $row->name,
            'email'      => $row->email,
            'schoolName' => $row->school->name,
        ]);
    }

    public function acceptJoin(Request $request, string $token)
    {
        $data = $request->validate([
            'password' => ['required', 'string', Password::defaults()],
        ]);

        $invite = Invite::where('id', $token)
            ->whereNull('accepted_at')
            ->whereNull('cancelled_at')
            ->first();
        if (! $invite || $invite->expires_at->isPast()) {
            return back()->with('error', __('auth.join.invalid'));
        }

        $user = DB::transaction(function () use ($invite, $data) {
            $userId = (string) Str::uuid();
            User::create([
                'id'            => $userId,
                'school_id'     => $invite->school_id,
                'name'          => $invite->name,
                'email'         => strtolower($invite->email),
                'password_hash' => Hash::make($data['password']),
                'role'          => $invite->role,
            ]);

            // `assigned_classes` may carry two shapes — the new structured
            // form `[{class_id, subjects[], is_primary}, ...]` (post-2026-04
            // invites with subject pickers) or the legacy flat string array
            // `["classId1", "classId2"]`. Normalize before inserting rows.
            $raw = $invite->assigned_classes ? json_decode($invite->assigned_classes, true) : [];
            $rows = [];
            foreach ((array) $raw as $i => $entry) {
                if (is_array($entry) && isset($entry['class_id'])) {
                    $rows[] = [
                        'class_id'   => $entry['class_id'],
                        'subjects'   => empty($entry['subjects']) ? null : json_encode($entry['subjects']),
                        'is_primary' => ! empty($entry['is_primary']),
                    ];
                } elseif (is_string($entry)) {
                    $rows[] = [
                        'class_id'   => $entry,
                        'subjects'   => null,
                        'is_primary' => $i === 0,
                    ];
                }
            }

            foreach ($rows as $r) {
                DB::table('teacher_classes')->insert([
                    'teacher_id' => $userId,
                    'class_id'   => $r['class_id'],
                    'is_primary' => $r['is_primary'] ? 1 : 0,
                    'subjects'   => $r['subjects'],
                    'created_at' => now(),
                ]);
            }

            $invite->update(['accepted_at' => now()]);
            return User::find($userId);
        });

        return $this->beginSession($user, '/dashboard');
    }

    /** ── Phone verification (OTP) ──────────────────────── */
    public function showVerifyPhone(Request $request, SmsService $sms)
    {
        $me = $request->attributes->get('me');
        if ($me->isPhoneVerified()) {
            return redirect()->route('dashboard');
        }

        // Auto-send the SMS on first visit (post-signup) so the user
        // doesn't have to click a button before they can start. Only
        // when ?send=1 is on the URL — protects against accidental
        // re-sends if the user refreshes the verify page.
        if ($request->query('send') === '1' && ! Cache::has(self::otpCacheKey($me->id))) {
            $phone = $me->phone ?? $me->school->phone;
            if ($phone) {
                $code = (string) random_int(100000, 999999);
                Cache::put(self::otpCacheKey($me->id), [
                    'code'     => $code,
                    'attempts' => 0,
                ], now()->addMinutes(10));
                $sms->send(
                    $me->school_id,
                    $me->name,
                    $phone,
                    'phone_otp',
                    ['code' => $code, 'schoolName' => $me->school->name],
                    'am',
                    $me->id,
                    $me->id,
                );
            }
        }

        return view('auth.verify-phone', [
            'phone' => $me->phone ?? $me->school->phone,
        ]);
    }

    /**
     * Generate + send a 6-digit OTP. Cache-backed (10-min TTL). The cache
     * key is per user, so re-requesting overwrites the prior code rather
     * than letting attackers stack codes.
     */
    public function sendVerifyPhone(Request $request, SmsService $sms)
    {
        $me = $request->attributes->get('me');
        if ($me->isPhoneVerified()) return redirect()->route('dashboard');

        $phone = $me->phone ?? $me->school->phone;
        if (! $phone) {
            return back()->with('error', __('auth.verify.noPhone'));
        }

        $code = (string) random_int(100000, 999999);
        Cache::put(self::otpCacheKey($me->id), [
            'code'     => $code,
            'attempts' => 0,
        ], now()->addMinutes(10));

        // SmsService logs the send + applies the standard quiet/billing
        // gates. We tolerate quiet-hour failures here — the user can
        // retry tomorrow morning, or skip and verify later from settings.
        $sms->send(
            $me->school_id,
            $me->name,
            $phone,
            'phone_otp',
            ['code' => $code, 'schoolName' => $me->school->name],
            'am',
            $me->id,
            $me->id,
        );

        return back()->with('toast', __('auth.verify.sent', ['phone' => $phone]));
    }

    public function submitVerifyPhone(Request $request)
    {
        $me = $request->attributes->get('me');
        if ($me->isPhoneVerified()) return redirect()->route('dashboard');

        $data = $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $key   = self::otpCacheKey($me->id);
        $entry = Cache::get($key);
        if (! $entry) {
            return back()->with('error', __('auth.verify.expired'));
        }
        if (($entry['attempts'] ?? 0) >= 5) {
            Cache::forget($key);
            return back()->with('error', __('auth.verify.tooManyAttempts'));
        }
        if (! hash_equals((string) $entry['code'], (string) $data['code'])) {
            Cache::put($key, ['code' => $entry['code'], 'attempts' => ($entry['attempts'] ?? 0) + 1],
                now()->addMinutes(10));
            return back()->with('error', __('auth.verify.wrongCode'));
        }

        Cache::forget($key);
        User::where('id', $me->id)->update([
            'phone_verified_at' => now(),
            // Email isn't independently verified — we're trusting that
            // the human who controls the phone owns the email they used
            // to sign up. Stamp both so the unverified banner clears.
            'email_verified_at' => now(),
        ]);
        return redirect()->route('dashboard')->with('toast', __('auth.verify.done'));
    }

    public function skipVerifyPhone(Request $request)
    {
        // Soft skip — they get a banner on the dashboard until they finish.
        // Paid Chapa checkout still gates on KYC + verification separately.
        return redirect()->route('dashboard');
    }

    private static function otpCacheKey(string $userId): string
    {
        return "phone_otp:{$userId}";
    }

    /** ── Helpers ───────────────────────────────────────── */
    private function beginSession(User $user, string $redirectTo)
    {
        $days = (int) config('auth.session_days', 30);
        $sessionId = Str::random(64);
        SessionRow::create([
            'id'               => $sessionId,
            'user_id'          => $user->id,
            'expires_at'       => now()->addDays($days),
            'last_activity_at' => now(),
        ]);

        $cookie = cookie(
            AuthSchool::SESSION_COOKIE,
            $sessionId,
            $days * 24 * 60,   // minutes
            '/', null,
            secure: app()->environment('production'),
            httpOnly: true,
            sameSite: 'lax',
        );

        return redirect($redirectTo)->withCookie($cookie);
    }
}

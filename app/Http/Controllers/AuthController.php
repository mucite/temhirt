<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthSchool;
use App\Http\Requests\RegisterSchoolRequest;
use App\Models\Invite;
use App\Models\PasswordResetToken;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Session as SessionRow;
use App\Models\User;
use App\Services\SmsService;
use App\Support\EthiopianPhone;
use App\Support\PasswordAttemptLimiter;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    /** ── Login ────────────────────────────────────────── */
    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        // Per-account lockout on top of the route's IP throttle. The IP
        // throttle catches a single-host brute force; this catches the
        // credential-stuffing case (many IPs hitting one account). Key
        // is the email — a wrong-email attempt still increments the
        // bucket for THAT email, not the legitimate owner's bucket.
        $email = strtolower($data['email']);
        if (($wait = PasswordAttemptLimiter::lockoutSeconds('login', $email)) !== null) {
            return back()->with('error', __('auth.login.lockedOut', [
                'minutes' => max(1, (int) ceil($wait / 60)),
            ]))->withInput();
        }

        $user = User::where('email', $email)->first();
        if (! $user || ! Hash::check($data['password'], $user->password_hash)) {
            PasswordAttemptLimiter::hit('login', $email);

            return back()->with('error', __('auth.login.invalid'))->withInput();
        }
        if ($user->deactivated_at !== null) {
            return back()->with('error', __('auth.login.deactivated'))->withInput();
        }

        // Password matched + account active — wipe the failure counter so
        // an earlier mistype doesn't compound over weeks.
        PasswordAttemptLimiter::clear('login', $email);

        $next = $request->input('next', '/dashboard');

        // 2FA gate: if the user has TOTP enrolled, defer session creation
        // and bounce them through the second-factor challenge. Cache holds
        // the pending state for 5 minutes (long enough to fish out the
        // phone, short enough that an interrupted login expires safely).
        if ($user->hasTotpEnabled()) {
            TwoFactorController::startPending($request, $user, $next);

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
    public function register(RegisterSchoolRequest $request)
    {
        $data = $request->validated();

        if (User::where('email', strtolower($data['email']))->exists()) {
            return back()->with('error', __('auth.signup.emailTaken'))->withInput();
        }

        $user = DB::transaction(function () use ($data) {
            $school = School::create([
                'id' => (string) Str::uuid(),
                'name' => $data['school_name'],
                'phone' => $data['school_phone'],
                'license_number' => $data['license_number'],
                'region' => $data['region'],
                'city' => $data['city'],
                'address' => $data['address'] ?? null,
                // school_type intentionally omitted at signup — adds form
                // friction without driving onboarding decisions. Captured
                // post-hoc by platform admin during KYC review if needed.
                'kyc_status' => 'pending',
                // sms_sender intentionally omitted — new schools use the
                // platform sender until/unless they register their own.
                'plan' => 'trial',
                'trial_ends_at' => now()->addDays((int) config('services.billing.trial_days', 14)),
            ]);

            return User::create([
                'id' => (string) Str::uuid(),
                'school_id' => $school->id,
                'name' => $data['principal_name'],
                'email' => strtolower($data['email']),
                'phone' => $data['principal_phone'],
                'password_hash' => Hash::make($data['password']),
                'role' => 'principal',
            ]);
        });

        // Real-time alert to the platform admin so a salesperson-driven
        // signup doesn't sit unverified for a day. Sent from the
        // platform-admin school context (TenantContext::runWithout) so
        // it bills platform side, not the new school. Failures are
        // swallowed — the signup itself must not depend on alerting
        // working (e.g., quiet-hour or the SMS gateway outage).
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
        if ($adminPhone === '') {
            return;
        }

        try {
            TenantContext::runWithout(function () use ($adminPhone, $newPrincipal) {
                app(SmsService::class)->send(
                    'platform-admin',
                    'Platform Admin',
                    $adminPhone,
                    'admin_new_signup',
                    [
                        'schoolName' => $newPrincipal->school?->name ?? 'New school',
                        'principalName' => $newPrincipal->name,
                        'phone' => $newPrincipal->phone,
                    ],
                    'en',
                    $newPrincipal->school_id,
                    null,
                );
            });
        } catch (\Throwable $e) {
            Log::warning('[ADMIN ALERT] failed', ['err' => $e->getMessage()]);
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

    /**
     * Addis Ababa is a chartered city, not a region with cities inside it —
     * the second-level unit is the sub-city (kifle ketema). 11 official
     * sub-cities since the 2020 reform that split Yeka and added Lemi
     * Kura. Stored as English values so the DB stays consistent across
     * UI locales; the localised label comes from `common.subcity.{slug}`.
     */
    public const ADDIS_SUBCITIES = [
        'Addis Ketema',
        'Akaky Kaliti',
        'Arada',
        'Bole',
        'Gullele',
        'Kirkos',
        'Kolfe Keranio',
        'Lemi Kura',
        'Lideta',
        'Nifas Silk-Lafto',
        'Yeka',
    ];

    /**
     * Dire Dawa is also a chartered city (city-administration). It runs
     * 9 urban kebeles + rural countryside; for school onboarding we only
     * need the urban / rural distinction since K-8 schools are almost
     * always sited in named urban kebeles.
     */
    public const DIRE_DAWA_SUBCITIES = [
        'Dire Dawa Urban',
        'Dire Dawa Rural',
    ];

    /**
     * Returns the sub-city dropdown for chartered-city regions (Addis
     * Ababa, Dire Dawa). Other regions use a free-text city/town field
     * since enumerating thousands of Ethiopian towns is impractical.
     *
     * @return array<int, string>|null
     */
    public static function subCitiesFor(?string $region): ?array
    {
        return match ($region) {
            'Addis Ababa' => self::ADDIS_SUBCITIES,
            'Dire Dawa' => self::DIRE_DAWA_SUBCITIES,
            default => null,
        };
    }

    /**
     * Localise a stored city value for display. Sub-city values are
     * translated via `common.subcity.{english}` so an Amharic-locale UI
     * shows "ቦሌ" instead of "Bole". Free-text town names ("Bahir Dar",
     * "Hawassa") have no key and pass through unchanged. Empty/null
     * values are returned as-is so callers can decide on their own
     * fallback (e.g. an em-dash placeholder).
     */
    public static function labelForCity(?string $city): ?string
    {
        if ($city === null || $city === '') {
            return $city;
        }
        $key = 'common.subcity.'.$city;

        return Lang::has($key) ? __($key) : $city;
    }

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
    public function showForgot()
    {
        return view('auth.forgot-password');
    }

    public function sendReset(Request $request, SmsService $sms)
    {
        $data = $request->validate(['email' => 'required|email']);
        $email = strtolower($data['email']);
        $user = User::with('school')->where('email', $email)->first();

        // Always pretend success — no account enumeration. Always redirect
        // to the code-entry page with the email pre-filled, whether or not
        // the email exists. If it doesn't, the code they got (none) won't
        // match — same UX as a wrong code.
        if ($user && $user->school) {
            // The user's own phone only. Falling back to the school's
            // number let whoever held the office phone reset any invited
            // user's password; invitees now give a phone when they join.
            $phone = $user->phone;
            if ($phone) {
                // Token == the code shown in SMS. 8 chars from a 31-char
                // alphabet (no 0/O/1/I/L to avoid copy-typo confusion) gives
                // ~8.5×10^11 keyspace; with the 5/min POST throttle and the
                // 30-min expiry, brute-force budget is ~150 guesses → safe.
                $code = self::generateResetCode();
                PasswordResetToken::create([
                    'id' => $code,
                    'user_id' => $user->id,
                    'expires_at' => now()->addMinutes(30),
                ]);

                $sms->send(
                    $user->school_id,
                    $user->name,
                    $phone,
                    'password_reset',
                    [
                        'name' => explode(' ', $user->name)[0] ?? $user->name,
                        'code' => $code,
                        'schoolName' => $user->school->name,
                    ],
                    'am',
                    $user->id,
                    $user->id,
                );

                if (! config('services.sms.api_key')) {
                    Log::info('[RESET CODE] '.$code.' for '.$email);
                }
            }
        }

        return redirect()->route('password.reset', ['email' => $email])
            ->with('toast', __('auth.forgot.sentToast'));
    }

    /** ── Reset password ────────────────────────────────── */

    /**
     * Code-entry form. Email comes from the query string (set by sendReset)
     * and is shown as a read-only chip so the user can confirm they're
     * resetting the right account. The code field is the only thing they
     * actually need to type from the SMS.
     */
    public function showResetForm(Request $request)
    {
        return view('auth.reset-password', [
            'email' => $request->query('email', ''),
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email',
            'code' => 'required|string|max:32',
            'new_password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        $code = strtoupper(trim((string) $data['code']));
        $user = User::where('email', strtolower($data['email']))->first();
        $row = $user
            ? PasswordResetToken::where('id', $code)->where('user_id', $user->id)->first()
            : null;

        if (! $row || $row->used_at || $row->expires_at->isPast()) {
            return back()
                ->with('error', __('auth.reset.codeInvalid'))
                ->withInput($request->only('email'));
        }

        DB::transaction(function () use ($row, $data) {
            User::where('id', $row->user_id)->update(['password_hash' => Hash::make($data['new_password'])]);
            $row->update(['used_at' => now()]);
            // Revoke all sessions for the user.
            SessionRow::where('user_id', $row->user_id)->delete();
        });

        // An SMS reset code proves the phone, not the authenticator — an
        // admin with TOTP still has to pass the second factor, exactly as
        // login() requires.
        if ($user->hasTotpEnabled()) {
            TwoFactorController::startPending($request, $user, '/dashboard');

            return redirect()->route('two-factor.challenge');
        }

        return $this->beginSession($user, '/dashboard');
    }

    /**
     * 8-char uppercase code from an unambiguous alphabet — `0 O 1 I L` are
     * stripped because they're easy to mis-read on a phone screen and
     * Amharic-speaking users typing into a Latin field shouldn't have to
     * guess "is that a one or an L". 31 chars × 8 positions ≈ 8.5×10^11.
     */
    private static function generateResetCode(): string
    {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $code;
    }

    /** ── Accept teacher invite ─────────────────────────── */
    public function showJoin(string $token)
    {
        $row = Invite::with('school')
            ->where('id', Invite::tokenHash($token))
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
            'token' => $token,
            'name' => $row->name,
            'email' => $row->email,
            'schoolName' => $row->school->name,
        ]);
    }

    public function acceptJoin(Request $request, string $token)
    {
        // The invitee's own phone: without one, password-reset codes went
        // to the school's office number, so whoever held that phone could
        // reset any invited teacher's password.
        if ($raw = $request->input('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $raw) ?? $raw]);
        }
        $data = $request->validate([
            'phone' => ['required', 'regex:'.EthiopianPhone::PATTERN],
            'password' => ['required', 'string', Password::defaults()],
        ]);

        $invite = Invite::findPendingByToken($token);
        if (! $invite) {
            return back()->with('error', __('auth.join.invalid'));
        }

        // users.email is globally unique. Without this the insert below
        // throws a raw QueryException and the invitee sees a 500 — which
        // happens whenever the address was already taken between the
        // principal issuing the invite and the teacher opening it.
        if (User::where('email', strtolower($invite->email))->exists()) {
            return back()->with('error', __('auth.join.emailTaken'));
        }

        $tokenHash = Invite::tokenHash($token);

        $user = DB::transaction(function () use ($invite, $data, $tokenHash) {
            // Claim the invite FIRST, conditionally, and require that we
            // are the request that flipped it. Two people opening the same
            // link at once previously both passed the check above and both
            // ran the insert; now exactly one wins and the loser is told
            // the link is spent rather than hitting a duplicate-key 500.
            $claimed = Invite::where('id', $tokenHash)
                ->whereNull('accepted_at')
                ->whereNull('cancelled_at')
                ->where('expires_at', '>', now())
                ->update(['accepted_at' => now()]);

            if ($claimed !== 1) {
                return null;
            }

            $userId = (string) Str::uuid();
            User::create([
                'id' => $userId,
                'school_id' => $invite->school_id,
                'name' => $invite->name,
                'email' => strtolower($invite->email),
                'phone' => $data['phone'],
                'password_hash' => Hash::make($data['password']),
                'role' => $invite->role,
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
                        'class_id' => $entry['class_id'],
                        'subjects' => is_array($entry['subjects'] ?? null) ? $entry['subjects'] : [],
                        'is_primary' => ! empty($entry['is_primary']),
                    ];
                } elseif (is_string($entry)) {
                    $rows[] = [
                        'class_id' => $entry,
                        'subjects' => [],
                        'is_primary' => $i === 0,
                    ];
                }
            }

            // Filter the snapshot against the school's *current* catalog
            // before writing pivot rows. If the principal removed/renamed
            // a subject between invite creation and acceptance, the stale
            // name would otherwise leak in here and bypass the catalog
            // sweep. Look up the per-class grade level in one query so we
            // can hit the right per-grade list.
            if (! empty($rows)) {
                $school = School::find($invite->school_id);
                $gradeByClass = SchoolClass::whereIn('id', array_column($rows, 'class_id'))
                    ->pluck('grade_level', 'id');

                foreach ($rows as $r) {
                    $kept = empty($r['subjects'])
                        ? []
                        : $school->filterToCatalog($gradeByClass[$r['class_id']] ?? null, $r['subjects']);

                    DB::table('teacher_classes')->insert([
                        'teacher_id' => $userId,
                        'class_id' => $r['class_id'],
                        'is_primary' => $r['is_primary'] ? 1 : 0,
                        'subjects' => empty($kept) ? null : json_encode($kept),
                        'created_at' => now(),
                    ]);
                }
            }

            return User::find($userId);
        });

        // Lost the claim race, or the invite was cancelled/expired between
        // the read above and the update.
        if (! $user) {
            return back()->with('error', __('auth.join.invalid'));
        }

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
                    'code' => $code,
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
        if ($me->isPhoneVerified()) {
            return redirect()->route('dashboard');
        }

        $phone = $me->phone ?? $me->school->phone;
        if (! $phone) {
            return back()->with('error', __('auth.verify.noPhone'));
        }

        $code = (string) random_int(100000, 999999);
        Cache::put(self::otpCacheKey($me->id), [
            'code' => $code,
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
        if ($me->isPhoneVerified()) {
            return redirect()->route('dashboard');
        }

        $data = $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $key = self::otpCacheKey($me->id);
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
    private function beginSession(User $user, ?string $redirectTo)
    {
        $days = (int) config('auth.session_days', 30);
        $sessionId = Str::random(64);
        SessionRow::create([
            'id' => $sessionId,
            'user_id' => $user->id,
            'expires_at' => now()->addDays($days),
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

        return redirect(self::sanitizeRedirectPath($redirectTo))->withCookie($cookie);
    }

    /**
     * Allow only same-origin relative paths through the post-auth redirect.
     * Login + 2FA accept a `?next=` hint so a deep link survives the auth
     * detour, but the only acceptable shape is a path beginning with a
     * single forward slash followed by a non-slash, non-backslash char —
     * everything else falls back to /dashboard.
     *
     * Without this, /login?next=//evil.com redirects the just-authenticated
     * user off-site (Laravel's redirect() accepts absolute URLs). The
     * landing page mimicking temhirt.com is then a clean phishing host —
     * the user sees the real domain in the address bar before they're
     * bounced. Backslash variants (\\evil.com, /\evil.com) are also
     * rejected because some browsers normalise \ to / before parsing.
     */
    public static function sanitizeRedirectPath(?string $path): string
    {
        $default = '/dashboard';
        if (! is_string($path) || $path === '') {
            return $default;
        }

        return preg_match('#^/[^/\\\\]#', $path) === 1 ? $path : $default;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PasswordAttemptLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FAQRCode\Google2FA;

/**
 * TOTP 2FA — second factor for super-admin login.
 *
 * Flow:
 *   1. Login validates email/password (AuthController) — if user has TOTP,
 *      session is NOT begun yet; instead we cache a "pending login" id and
 *      redirect to /two-factor/challenge.
 *   2. User enters their 6-digit code; on success we begin the real session.
 *   3. Recovery codes (8, single-use, hashed) are accepted in lieu of TOTP
 *      if the user lost their phone.
 *
 * Setup flow (logged-in admin without TOTP enrolled):
 *   /admin/security → showSetup → submitSetup → showRecovery
 */
class TwoFactorController extends Controller
{
    private const PENDING_TTL = 300;   // 5 minutes to enter the code

    private const PENDING_COOKIE = 'tfa_pending';   // holds the per-login nonce

    /** ── Login challenge (post-password) ───────────────── */
    public function showChallenge(Request $request)
    {
        $pending = Cache::get(self::pendingKey($request));
        if (! $pending) {
            return redirect()->route('login')
                ->with('error', __('auth.tfa.expired'));
        }

        return view('auth.two-factor', ['pending' => true]);
    }

    public function submitChallenge(Request $request, AuthController $auth)
    {
        $pending = Cache::get(self::pendingKey($request));
        if (! $pending) {
            return redirect()->route('login')->with('error', __('auth.tfa.expired'));
        }

        $data = $request->validate([
            'code' => 'required|string|min:6|max:32',
        ]);

        $user = User::find($pending['user_id']);
        if (! $user || ! $user->hasTotpEnabled()) {
            Cache::forget(self::pendingKey($request));

            return redirect()->route('login');
        }

        if (! self::verifyCode($user, $data['code'])) {
            return back()->with('error', __('auth.tfa.invalid'));
        }

        Cache::forget(self::pendingKey($request));

        return $auth->beginSessionPublic($user, $pending['next'] ?? '/dashboard');
    }

    /** ── Setup (logged-in user enrolling) ──────────────── */
    public function showSetup(Request $request)
    {
        $me = $request->attributes->get('me');
        if ($me->hasTotpEnabled()) {
            return redirect()->route('admin.dashboard')
                ->with('toast', __('auth.tfa.alreadyEnabled'));
        }

        // Stash a fresh secret on the session for this enrollment — only
        // commit to the DB after the user proves they can read it back.
        $g2fa = new Google2FA;
        $secret = session('tfa.setup.secret') ?: $g2fa->generateSecretKey();
        session(['tfa.setup.secret' => $secret]);

        $issuer = config('app.name', 'Temhirt');
        // pragmarx/google2fa-qrcode returns one of two shapes depending on
        // which QR backend the host has installed: raw SVG XML (BaconQR's
        // SvgImageBackEnd) on machines with no imagick/gd, OR a base64
        // PNG data URI (Bacon's ImagickBackEnd / GdBackEnd) when those
        // are available. Normalize to a data URI either way so the view
        // can always use a plain <img src>.
        $qr = $g2fa->getQRCodeInline($issuer, $me->email, $secret);
        if (str_starts_with($qr, '<?xml') || str_starts_with($qr, '<svg')) {
            $qr = 'data:image/svg+xml;base64,'.base64_encode($qr);
        }

        return view('auth.two-factor-setup', [
            'secret' => $secret,
            'qrSrc' => $qr,
        ]);
    }

    public function submitSetup(Request $request)
    {
        $me = $request->attributes->get('me');
        if ($me->hasTotpEnabled()) {
            return redirect()->route('admin.dashboard');
        }

        $secret = session('tfa.setup.secret');
        if (! $secret) {
            return redirect()->route('admin.security')
                ->with('error', __('auth.tfa.expired'));
        }

        $data = $request->validate(['code' => 'required|string|min:6|max:6']);

        $g2fa = new Google2FA;
        // Window of 1 = ±30s tolerance; covers typical phone clock skew.
        if (! $g2fa->verifyKey($secret, $data['code'], 1)) {
            return back()->with('error', __('auth.tfa.invalid'));
        }

        // Generate 8 recovery codes — bcrypt-hashed, single-use. Stored
        // encrypted-at-rest via the User model cast.
        $plain = collect(range(1, 8))->map(fn () => self::makeRecoveryCode())->all();
        $hashed = array_map(fn ($c) => Hash::make($c), $plain);

        // Use the model instance + save() so the 'encrypted' / 'encrypted:array'
        // casts apply. Mass builder updates (User::where->update) bypass casts
        // and would write plaintext, then DecryptException on read.
        $fresh = User::find($me->id);
        $fresh->totp_secret = $secret;
        $fresh->totp_enabled_at = now();
        $fresh->totp_recovery = $hashed;
        $fresh->save();

        // Show plain codes ONCE — user must print/save before continuing.
        // Stashed on flash so refreshing the destination doesn't leak.
        session()->forget('tfa.setup.secret');

        return redirect()->route('admin.security.recovery')
            ->with('tfa.recovery.codes', $plain);
    }

    public function showRecovery(Request $request)
    {
        $codes = session('tfa.recovery.codes');
        if (! $codes) {
            return redirect()->route('admin.dashboard');
        }

        return view('auth.two-factor-recovery', ['codes' => $codes]);
    }

    public function disable(Request $request)
    {
        $me = $request->attributes->get('me');
        $data = $request->validate([
            'password' => 'required|string',
            'code' => 'required|string',
        ]);
        if (($wait = PasswordAttemptLimiter::lockoutSeconds('tfa-disable', $me->email)) !== null) {
            return back()->with('error', __('auth.login.lockedOut', ['minutes' => max(1, (int) ceil($wait / 60))]));
        }
        // Password AND a current code: a stolen session alone must not be
        // able to switch 2FA off and enrol the attacker's authenticator.
        if (! Hash::check($data['password'], $me->password_hash)) {
            PasswordAttemptLimiter::hit('tfa-disable', $me->email);

            return back()->with('error', __('auth.tfa.disable.wrongPw'));
        }
        // Eloquent instance save so the encrypted casts run on the way down.
        $fresh = User::find($me->id);
        if (! self::verifyCode($fresh, $data['code'])) {
            PasswordAttemptLimiter::hit('tfa-disable', $me->email);

            return back()->with('error', __('auth.tfa.invalid'));
        }
        PasswordAttemptLimiter::clear('tfa-disable', $me->email);
        $fresh->totp_secret = null;
        $fresh->totp_enabled_at = null;
        $fresh->totp_recovery = null;
        $fresh->save();

        return back()->with('toast', __('auth.tfa.disable.done'));
    }

    /** ── Internal helpers ──────────────────────────────── */

    /**
     * Verify a TOTP code OR a recovery code. Recovery codes are single-use;
     * matched code is stripped from the array on use.
     */
    public static function verifyCode(User $user, string $code): bool
    {
        $code = trim($code);

        $g2fa = new Google2FA;
        if (mb_strlen($code) === 6 && ctype_digit($code)) {
            if (! $g2fa->verifyKey($user->totp_secret, $code, 1)) {
                return false;
            }

            // Single use. With a ±1 step window a code stays valid for
            // about 90s, so a code seen over someone's shoulder or in a
            // phishing relay could be replayed. Cache::add only succeeds
            // for the first use; the key outlives the code's validity.
            return Cache::add('tfa.used:'.$user->id.':'.$code, true, now()->addSeconds(120));
        }

        // Recovery code path. Compare against each hashed code; on hit,
        // remove it from the user's recovery list (single-use). Use
        // Eloquent save() so the encrypted:array cast applies on write.
        $codes = $user->totp_recovery ?? [];
        foreach ($codes as $i => $hashed) {
            if (Hash::check($code, $hashed)) {
                array_splice($codes, $i, 1);
                $fresh = User::find($user->id);
                $fresh->totp_recovery = $codes;
                $fresh->save();

                return true;
            }
        }

        return false;
    }

    /**
     * Cache key for the pending-login state, bound to a per-login nonce carried
     * in an encrypted, httpOnly cookie (see startPending).
     *
     * The old key was sha1(ip|userAgent). Under a shared NAT public IP — a
     * whole school on one office router — two admins on the same browser
     * version produced the *same* fingerprint, so the second to log in
     * silently clobbered the first's pending record. The nonce is random and
     * unique per login attempt, so keys never collide; it's also a stronger
     * cross-browser binding than the old fingerprint (another browser simply
     * won't hold the cookie), which is what the fingerprint was for.
     *
     * No cookie (expired / direct hit / different browser) → a sentinel key
     * that can't match a live record, so callers treat it as expired.
     */
    public static function pendingKey(Request $request): string
    {
        $nonce = (string) $request->cookie(self::PENDING_COOKIE);

        return $nonce === '' ? 'tfa.pending:none' : 'tfa.pending:'.$nonce;
    }

    public static function startPending(Request $request, User $user, string $next): void
    {
        $nonce = Str::random(40);

        Cache::put('tfa.pending:'.$nonce, [
            'user_id' => $user->id,
            'next' => $next,
            'started' => now()->toIso8601String(),
        ], self::PENDING_TTL);

        // Queue the nonce onto the outgoing redirect. httpOnly (JS can't read
        // it), SameSite=Lax so it survives the same-site redirect + POST back,
        // and encrypted by the EncryptCookies middleware on the way out.
        // Lifetime tracks the cache TTL so a stale cookie can't outlive its
        // record. Cache::forget in submit/show clears the record; the cookie
        // just expires.
        Cookie::queue(Cookie::make(
            self::PENDING_COOKIE,
            $nonce,
            (int) (self::PENDING_TTL / 60),
            null, null, null,
            true,   // httpOnly
            false,
            'lax',
        ));
    }

    private static function makeRecoveryCode(): string
    {
        // 4-4 hex groups, easy to read and re-type. 16^8 = 4.3B per code,
        // 8 codes = practically un-guessable in 5 attempts.
        return Str::lower(Str::random(4)).'-'.Str::lower(Str::random(4));
    }
}

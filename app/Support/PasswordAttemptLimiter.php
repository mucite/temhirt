<?php

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-account lockout for password verification.
 *
 * The route-level `throttle:5,1` middleware on /login is IP-keyed and
 * only catches single-host brute force. This helper keys on email so
 * a credential-stuffing attack from a botnet — many IPs, one target
 * account — also gets stopped after MAX_ATTEMPTS failures.
 *
 * Same helper protects the `current_password` re-entry on
 * /settings/account so a stolen-session attacker can't grind out the
 * password against the change-password form either.
 *
 * Storage is the `cache` driver (file by default in this app, see
 * .env CACHE_STORE). RateLimiter ignores stale buckets automatically —
 * after DECAY_SECONDS the counter resets without us scrubbing keys.
 */
class PasswordAttemptLimiter
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 900; // 15 min

    /**
     * Build the rate-limit key for a given (action, email).
     * Email is lower-cased so case variants don't get separate buckets.
     */
    public static function key(string $action, string $email): string
    {
        return 'pw-attempt:'.$action.':'.strtolower(trim($email));
    }

    /**
     * Returns the seconds-until-unlock if the bucket is full. Caller
     * should refuse the password check when this is non-null and surface
     * the wait window in the user-facing error message.
     */
    public static function lockoutSeconds(string $action, string $email): ?int
    {
        $key = self::key($action, $email);
        if (! RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return null;
        }

        return RateLimiter::availableIn($key);
    }

    /**
     * Record a failed attempt. Call this AFTER Hash::check returns false
     * (or the email lookup misses) — successful attempts must clear()
     * the bucket so a legitimate user isn't penalised for an earlier
     * fat-fingered try.
     */
    public static function hit(string $action, string $email): void
    {
        RateLimiter::hit(self::key($action, $email), self::DECAY_SECONDS);
    }

    /**
     * Wipe the counter on a successful password verification so the
     * legitimate owner doesn't accumulate failures over weeks.
     */
    public static function clear(string $action, string $email): void
    {
        RateLimiter::clear(self::key($action, $email));
    }
}

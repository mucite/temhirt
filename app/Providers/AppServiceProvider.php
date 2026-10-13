<?php

namespace App\Providers;

use App\Http\Controllers\TwoFactorController;
use App\Models\User;
use App\Services\ChapaService;
use App\Services\Sms\AfroGateway;
use App\Services\Sms\NullGateway;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped, not singleton: SmsService caches school rows (sender,
        // plan). A singleton lives for a queue worker's whole life, so jobs
        // kept using a sender an admin had already changed. Scoped
        // instances are reset per request and per queued job.
        $this->app->scoped(SmsService::class);
        $this->app->singleton(ChapaService::class);

        // Pluggable SMS gateway. Read `services.sms.driver` and bind the
        // matching implementation. Adding a new provider = adding one class
        // under App\Services\Sms\ and one match arm here.
        //
        // Auto-fallback: if the configured driver needs credentials but
        // SMS_API_KEY is empty, fall back to NullGateway with a warning.
        // Local dev with an empty .env value gets the no-op gateway
        // automatically — the alternative is the real gateway
        // endpoint returning 401 every time the billing-reminder cron
        // runs, which fills the log with red herrings. Production
        // refuses to deploy with __FILL__ placeholders (deploy.sh
        // checks), so this branch only activates in dev/staging.
        $this->app->singleton(SmsGateway::class, function () {
            $driver = (string) config('services.sms.driver', 'afromessage');
            $apiKey = (string) config('services.sms.api_key', '');

            if ($driver === 'null' || ($driver === 'afromessage' && $apiKey === '')) {
                return new NullGateway;
            }

            return match ($driver) {
                'afromessage' => new AfroGateway,
                default => throw new \RuntimeException("Unknown SMS driver: {$driver}"),
            };
        });
    }

    public function boot(): void
    {
        // Single password policy used everywhere we accept a new password
        // (signup, reset, account change, invite acceptance). Minimum
        // length + at least one letter + one number — strong enough to
        // resist trivial attacks without locking out non-tech-savvy
        // principals with overly complex rules.
        Password::defaults(function () {
            return Password::min(8)->letters()->numbers();
        });

        // Cookie names that must NOT be encrypted by Laravel.
        // Our auth + scope + lang cookies are written with raw values our
        // own middleware reads — Laravel's CookieEncrypter would otherwise
        // reject them as tampered.
        $this->app->afterResolving(EncryptCookies::class, function (EncryptCookies $middleware) {
            $middleware->disableFor([
                'tmh_session',
                'tmh_class',
                'tmh_ui_lang',
                'tmh-theme',     // client-side localStorage mirror, not sensitive
            ]);
        });

        // Login throttle, keyed by IP *and* submitted email — not IP alone.
        // A whole school shares one NAT public IP; a bare per-IP cap turns
        // the 8am login rush (many teachers on one office router) into a
        // 429 for everyone once ~10 requests land in a minute. Folding the
        // email into the key means one person's retries never eat another
        // colleague's budget, so the ceiling can be generous. The real
        // per-account brute-force gate is PasswordAttemptLimiter (5/15min
        // per email); this limiter only exists to blunt raw request floods.
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(20)->by($request->ip().'|'.$email);
        });

        // 2FA challenge throttle, keyed by the *account being challenged* — not
        // IP. Same shared-NAT trap as login: a whole school on one office
        // router shares a public IP, so a bare per-IP cap (the old
        // throttle:8,5) turned a couple of admins doing their morning 2FA into
        // a 429 for the whole building. But unlike login, this limiter IS the
        // TOTP brute-force gate — there's no separate PasswordAttemptLimiter
        // behind it — so it must key on the account, not the source. The
        // pending-login cache record (TwoFactorController::pendingKey, itself
        // keyed by IP+UA) carries the user_id mid-challenge; fold that in so
        // every admin gets their own 8-per-5-min budget while the per-account
        // ceiling that stops code-guessing stays intact even across rotating
        // IPs. Fall back to IP+UA when there's no pending record (expired /
        // direct hit) rather than dumping everyone into one global bucket.
        RateLimiter::for('two-factor', function (Request $request) {
            $pending = Cache::get(TwoFactorController::pendingKey($request));
            $who = $pending['user_id'] ?? 'anon:'.sha1($request->ip().'|'.$request->userAgent());

            return Limit::perMinutes(5, 8)->by('tfa|'.$who);
        });

        // Every other throttle, keyed by who is acting and on what — never by IP alone.
        //
        // The routes used plain throttle:N,M. That keys on $request->user(), which is always null here
        // (auth.school is our own session, not a Laravel guard), so it fell back to the IP — and the
        // key carries no route, so every one of those routes shared a single counter per IP. A school
        // on one office router, or parents and teachers behind a carrier's shared address, used up each
        // other's allowance across unrelated actions: a few notes from one teacher, a test SMS from the
        // principal, and the next person to send anything got 429 "for no reason". The same trap the
        // login and two-factor limiters above were already fixed for.
        //
        // Signed in: per user and action (auth.school runs first and sets `me`). Signed out: per action
        // and the account it targets, with the IP only where there is nothing better.
        $actor = function (Request $request): string {
            $me = $request->attributes->get('me');

            return $me instanceof User ? (string) $me->id : 'ip:'.$request->ip();
        };
        $email = fn (Request $request): string => strtolower(trim((string) $request->input('email', '')));

        foreach ([
            'sms-test' => [5, 1],
            'verify-send' => [3, 10],
            'verify-submit' => [10, 5],
            'student-note' => [10, 60],
            'urgent-note' => [5, 60],
            'tuition-reminder' => [10, 60],
            'tuition-reminders-bulk' => [6, 60],
        ] as $name => [$max, $minutes]) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinutes($minutes, $max)
                ->by($name.'|'.$actor($request)));
        }

        // A new school per address per hour, as before, but per address being signed up rather than
        // per building: a second principal on the same network is not the first one retrying.
        RateLimiter::for('signup', fn (Request $request) => Limit::perMinutes(60, 3)
            ->by('signup|'.$request->ip().'|'.$email($request)));
        RateLimiter::for('forgot-password', fn (Request $request) => Limit::perMinutes(10, 3)
            ->by('forgot|'.$email($request)));
        // Keyed by the account alone: this is what bounds guessing a reset code, and an attacker
        // rotating addresses must not get a fresh five a minute with each one.
        RateLimiter::for('reset-password', fn (Request $request) => Limit::perMinute(5)
            ->by('reset|'.$email($request)));
        RateLimiter::for('join', fn (Request $request) => Limit::perMinute(5)
            ->by('join|'.sha1((string) $request->route('token'))));

        // Force HTTPS URL generation when behind a TLS-terminating proxy
        // (Vercel / Cloudflare / cPanel + Engintron). The `X-Forwarded-Proto`
        // header is what triggers the trust.
        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }
    }
}

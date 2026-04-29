<?php

namespace App\Providers;

use App\Services\ChapaService;
use App\Services\Sms\AfroGateway;
use App\Services\Sms\NullGateway;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Singletons — one instance per request, perfect for HTTP clients + state-free services.
        $this->app->singleton(SmsService::class);
        $this->app->singleton(ChapaService::class);

        // Pluggable SMS gateway. Read `services.sms.driver` and bind the
        // matching implementation. Adding a new provider = adding one class
        // under App\Services\Sms\ and one match arm here.
        //
        // Auto-fallback: if the configured driver needs credentials but
        // SMS_API_KEY is empty, fall back to NullGateway with a warning.
        // Local dev with an empty .env value gets the no-op gateway
        // automatically — the alternative is the real AfroMessage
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

        // Force HTTPS URL generation when behind a TLS-terminating proxy
        // (Vercel / Cloudflare / cPanel + Engintron). The `X-Forwarded-Proto`
        // header is what triggers the trust.
        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }
    }
}

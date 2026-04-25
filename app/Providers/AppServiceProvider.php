<?php

namespace App\Providers;

use App\Services\ChapaService;
use App\Services\Sms\AfroGateway;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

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
        $this->app->singleton(SmsGateway::class, function () {
            $driver = (string) config('services.sms.driver', 'afromessage');
            return match ($driver) {
                'afromessage' => new AfroGateway(),
                default       => throw new \RuntimeException("Unknown SMS driver: {$driver}"),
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
        \Illuminate\Validation\Rules\Password::defaults(function () {
            return \Illuminate\Validation\Rules\Password::min(8)->letters()->numbers();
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

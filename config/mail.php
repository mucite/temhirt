<?php

// Mail configuration for Temhirt. Default driver is `log` so the app
// works in dev without a provider — security alerts land in
// storage/logs/laravel.log instead of being silently dropped. Production
// flips MAIL_MAILER to `ses` (or `smtp` / `postmark` / `resend`) and
// fills in the matching env vars below.
//
// Laravel ships with this template; we reproduce it here so the app
// has a predictable mail config without depending on the framework's
// internal defaults (helpful for static analysis + when reading code).

return [

    'default' => env('MAIL_MAILER', 'log'),

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        // Mailtrap Sending API (transactional). The package's service
        // provider (MailtrapSdkProvider) auto-registers the transport
        // and merges host + apiKey into `services.mailtrap-sdk` from
        // MAILTRAP_HOST + MAILTRAP_API_KEY. This is the production
        // target for non-SMS notifications — teacher invites today,
        // password-recovery / billing receipts later.
        'mailtrap-sdk' => [
            'transport' => 'mailtrap-sdk',
        ],
    ],

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'no-reply@temhirt.et'),
        'name' => env('MAIL_FROM_NAME', 'Temhirt'),
    ],
];

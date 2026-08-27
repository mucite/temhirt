<?php

return [

    // Pluggable SMS gateway. The active driver is bound in AppServiceProvider.
    // Change `driver` (and add a matching implementation under
    // App\Services\Sms\) to swap providers — no controller / view / template
    // changes are needed because the rest of the app talks to SmsGateway.
    'sms' => [
        'driver' => env('SMS_DRIVER', 'afromessage'),
        'api_key' => env('SMS_API_KEY', env('AFRO_SMS_API_KEY')),
        // Bootstrap fallback only — used until the platform-admin row's
        // sms_sender column is configured on /admin/schools. Leave unset
        // (no .env entry) and SmsService refuses every send with a clear
        // sms.error.senderNotAllocated until allocation happens.
        'sender' => env('SMS_SENDER', env('AFRO_SMS_SENDER')),

        // AfroMessage `from` (identifier_id / short code). Per the API
        // docs (Send Bulk SMS), the bulk_send endpoint accepts `from`
        // alongside `sender`. The Bearer JWT already encodes a default
        // identifier — passing `from` to /api/send returns 401-12, so
        // single-send must omit it. Some AfroMessage accounts require
        // it explicitly for /api/bulk_send (when more than one short
        // code is registered to the workspace), so we send it ONLY for
        // bulk and ONLY when this env var is set. Leave empty for the
        // common one-identifier-per-account setup.
        'identifier_id' => env('SMS_IDENTIFIER_ID', ''),

        // Cost + capacity book-keeping for the platform-side dashboard.
        // These come from the AfroMessage tier you're currently on; update
        // SMS_TIER in .env when you upgrade. Per-SMS rate is in birr,
        // pre-VAT. Daily cap is the gateway's hard cap on total sends.
        //
        // unit_cost_etb is the price of ONE BILLED SEGMENT, pre-VAT.
        // 0.345 × 1.15 VAT = 0.39675 ETB, the live AfroMessage rate.
        //
        // avg_segments is now only a *display* conversion, not a billing
        // input: every sms_messages row stores its own `segments` count
        // (App\Sms\Segments), the caps budget SUM(segments), and cost
        // readouts price the real total. What it still does is turn a
        // segment allowance into the message-equivalent shown to schools
        // — BillingGate::monthlyMessageAllowance() and friends — because
        // "segment" is a telecoms term no principal should have to learn.
        //
        // 2 is the measured average across every send site for a normal
        // Amharic template mix (UCS-2: 70 characters per segment, 67 once
        // multipart, and every parent-facing template but announce_general
        // is longer than that). Changing it changes advertised message
        // counts — not what is enforced, and not what anything costs.
        'tier' => env('SMS_TIER', 'small'),         // small | medium | enterprise
        'unit_cost_etb' => (float) env('SMS_UNIT_COST_ETB', 0.345),
        'avg_segments' => (float) env('SMS_AVG_SEGMENTS', 2),
        'plan_fee_etb' => (float) env('SMS_PLAN_FEE_ETB', 1999),
        'daily_cap' => (int) env('SMS_DAILY_CAP', 1000),
        'vat_pct' => (float) env('SMS_VAT_PCT', 15),

        // Daily quiet-hours window. SMS outside [start, end) is logged as
        // 'skipped' with an after-hours reason and never reaches the
        // gateway. Times are Africa/Addis_Ababa "HH:MM" — string compare
        // works because that format is lexicographically ordered.
        // How long the SMS audit log keeps each row before the daily
        // prune deletes it. This is a PUBLISHED commitment, not just an
        // operational knob: the Privacy Policy and the DPA both quote it
        // (via the :retention placeholder), so changing it changes what
        // we tell schools. Keep the two in step — a policy promising
        // longer retention than the prune actually honours is the failure
        // mode this centralisation exists to prevent.
        'retention_days' => (int) env('SMS_RETENTION_DAYS', 90),

        'send_window_start' => env('SMS_SEND_START_TIME', '06:00'),
        'send_window_end' => env('SMS_SEND_END_TIME', '21:00'),

        // Evening-push hour. Templates whose type is in
        // Templates::EVENING_PUSH_TYPES (currently grade + note) are
        // intentionally held back until this time, so the parent reads
        // them when the student is home and the message can drive a
        // conversation ("you got 4/10 on math — let's talk about it")
        // or a reminder ("homework due tomorrow"). Anything composed
        // before this hour is deferred to today at this hour; anything
        // composed after fires immediately while still within the
        // daily window.
        'evening_push_start' => env('SMS_EVENING_PUSH_TIME', '17:00'),

        // Minimum minutes between urgent per-student SMS sends from the
        // same school. The urgent path bypasses the 06:00–21:00 quiet
        // window and the per-recipient daily cap, so a rate limit is the
        // abuse guardrail — without it, a stressed teacher could fire 5x
        // at 23:00. The interval is chosen to (a) let a real situation
        // update flow ("Liya is being collected by her uncle" → "Uncle
        // arrived, all good") with a sensible composing pause between
        // messages, and (b) bound the bypass to a defensible cadence.
        // Past the limit, staff can still send a regular note (which
        // defers politely to evening), or call the parent directly.
        'urgent_min_interval_minutes' => (int) env('SMS_URGENT_MIN_INTERVAL_MINUTES', 10),
    ],

    'chapa' => [
        // Live keys — used for any school whose chapa_sandbox flag is OFF.
        'secret_key' => env('CHAPA_SECRET_KEY'),
        'webhook_secret' => env('CHAPA_WEBHOOK_SECRET'),

        // Sandbox keys (Chapa's CHASECK_TEST-... pair). Used only for
        // schools an admin has explicitly flagged chapa_sandbox=true on
        // /admin/schools — typically demo schools sales spins up to
        // walk a customer through the full Subscribe → checkout →
        // school-active flow without moving real money. Production
        // schools never touch these. Leave unset on environments
        // where you don't want sandbox available at all.
        'sandbox_secret_key' => env('CHAPA_SANDBOX_SECRET_KEY'),
        'sandbox_webhook_secret' => env('CHAPA_SANDBOX_WEBHOOK_SECRET'),
    ],

    // Plan prices — single source of truth, read from .env so the published
    // price can be updated everywhere (Chapa checkout amount, landing page,
    // settings/billing, legal terms, SEO meta description) by editing one
    // line and restarting the app. No code change required.
    //
    // Price is in *whole birr* (Chapa expects an integer ETB amount and
    // we display the same number). The listed price is **inclusive of
    // Chapa's processing fee** — the school pays exactly what's
    // advertised. Change the value in .env and rerun
    // `php artisan config:cache` on the host (or just clear the cache).
    'billing' => [
        // Priced against the real AfroMessage rate (0.39675 ETB per
        // segment, VAT-in) and the two-segments-per-message reality of
        // Amharic. Worst case is a school that empties its monthly
        // allowance every month:
        //
        //   BillingGate::MONTHLY_SEGMENT_CAP       8,000 segments/month
        //   × 0.39675 ETB/segment              = 3,174.00 ETB/month
        //   × 3 months                         = 9,522.00 ETB/quarter
        //   against 19,900 of revenue          =   ~52% gross margin
        //
        // That is a floor, not an estimate: the allowance is enforced in
        // the same unit we are billed in, so no message length can push
        // the bill past it. A typical month — ~3,450 messages at the
        // measured ~2.03 segments each, i.e. ~7,000 segments — leaves
        // ~58%.
        //
        // Price and MONTHLY_SEGMENT_CAP are one decision, not two — the cap
        // is what bounds the gateway bill on a flat fee, so it is derived
        // from this number and the target margin. Change one, change the
        // other; the derivation lives on BillingGate::MONTHLY_SEGMENT_CAP.
        //
        // For the school, 19,900/quarter at STUDENT_CAP (800) is 8.29 ETB
        // per student per month, covering every teacher and class.
        //
        // The old 11,800 was set when unit_cost_etb was 0.1725 and nothing
        // counted segments — a cost model 4× too cheap, under which a
        // school using its full cap cost more in SMS than it paid.
        'school_price_etb' => (int) env('BILLING_SCHOOL_PRICE_ETB', 19900),
        // Sold as 1,000 messages, credited as 2,000 segments ≈ 793.50 ETB
        // of gateway cost, so ~55% margin. This is the release valve for a
        // school that empties its monthly allowance: buy segments, keep
        // sending, still bounded by the daily ceiling. The old 850 left 7%
        // before Chapa's fee — a top-up that sold at a loss the moment
        // anyone sent a long note.
        'topup_1k_price_etb' => (int) env('BILLING_TOPUP_1K_PRICE_ETB', 1750),
        // Trial length in days. New schools (signup, admin-created,
        // demo-seeded) get this many days of trial. Change in .env to
        // run a longer-trial promo or tighten the founder's exposure.
        // Note: some marketing copy ("14-day free trial") is hardcoded
        // in lang/landing — update those manually if you change this.
        'trial_days' => (int) env('BILLING_TRIAL_DAYS', 14),
    ],

    // Platform support contact — shown to schools wherever we tell them to
    // "contact support" (SMS sender setup, billing issues, etc.). Both
    // channels because principals are more likely to call than email.
    'support' => [
        'email' => env('SUPPORT_EMAIL', 'info@easymaz.com'),
        'phone' => env('SUPPORT_PHONE', '+251911000000'),
    ],

    // SEO. Google Search Console is verified by DNS TXT record on the
    // domain, not by a meta tag — a Domain-type property covers
    // http/https/www and every subdomain, and has no HTML-tag method. So
    // there's nothing for the app to render and no env var to carry.
    'seo' => [
        // IndexNow — Bing/Yandex/etc. instant-indexing protocol. The key
        // doubles as the filename served at /{key}.txt; crawlers fetch
        // that to confirm we own the host before honouring URL pings.
        // Generate once with `php -r "echo bin2hex(random_bytes(16));"`,
        // stash in INDEXNOW_KEY, then run `php artisan seo:indexnow`
        // after content updates.
        'indexnow_key' => env('INDEXNOW_KEY', ''),
    ],

    // External cron pinger — fallback for hosts that won't (or can't) run
    // a system cron on `php artisan schedule:run`. When set, the public
    // route GET /internal/cron-tick?token=<this> runs schedule:run on
    // each hit. Pair it with a free service like cron-job.org pinging
    // every minute. Generate with `php -r "echo bin2hex(random_bytes(32));"`
    // and keep secret — anyone with the token can drain the queue and
    // fire all scheduled tasks.
    'cron' => [
        'tick_token' => env('CRON_TICK_TOKEN', ''),
    ],

    // Platform-wide costs the admin P&L curve subtracts from revenue.
    // Hosting is a guess until you actually pay for VPS/Plesk; tune via
    // env when the bill arrives. Set to 0 if your hosting is free.
    'platform' => [
        'hosting_fee_etb' => (float) env('HOSTING_FEE_ETB', 1500),
    ],

    // Stub used by Laravel's mailer config. We don't send email; SMS is the
    // only channel. Keep here to satisfy framework defaults.
    'postmark' => ['token' => env('POSTMARK_TOKEN')],

];

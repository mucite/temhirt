# Temhirt — School–Parent SMS Bridge

Production-ready Laravel 11 implementation. Same MySQL schema and SMS templates as the Next.js version. Deploys to any cPanel/shared host with PHP 8.2+ and one-click Laravel.

## What's working end-to-end

| Feature | Status | Notes |
|---------|--------|-------|
| **Auth** (login, signup, logout, forgot/reset, teacher invite) | ✓ | Custom session table, bcrypt hashing |
| **Dashboard** | ✓ | Greeting, stats, quick actions, recent announcements |
| **Attendance** | ✓ | Toggle list (Alpine), bulk save, per-absent-student SMS |
| **Grades** | ✓ | Single + bundled multi-subject SMS, tone-aware templates |
| **Announcements** | ✓ | List + compose, audience picker (school-wide vs class-only) |
| **Students** | ✓ | List, detail, add (with welcome SMS), CSV import |
| **SMS Log** | ✓ | Filter chips, status tiles, 500-row cap with honest indicator |
| **Settings** (account, school, classes, teachers, billing) | ✓ | All five sub-pages |
| **Subscriptions / Chapa billing** | ✓ | Init → checkout → webhook → activate. Mock mode in dev. |
| **SMS / Afro Messaging** | ✓ | GET form, Unicode-safe, billing gate before every send |
| **i18n** (am ↔ en, 520 keys) | ✓ | Toggle in user menu, cookie-persisted, default Amharic |
| **Light/dark theme** | ✓ | localStorage, system-aware, identical palette to JS version |
| **Mobile / tablet / desktop responsive** | ✓ | Mobile-first throughout, sidebar drawer on small screens |

## Stack

- **Laravel 11** (PHP 8.2+)
- **MySQL 8** (same schema as the Next.js version — apps point at the same DB)
- **Tailwind CSS v4** (PostCSS-based, design tokens in `resources/css/app.css`)
- **Alpine.js** for client interactivity (~15 kB total)
- **No Livewire / Inertia** — server-rendered Blade, progressive enhancement
- **Afro Messaging** for SMS, **Chapa** for billing

## Bootstrap

```bash
# 1. Create the Laravel skeleton
composer create-project laravel/laravel my-app
cd my-app

# 2. Overlay this folder onto the skeleton
cp -r ../<this-folder>/{app,bootstrap,config,database,lang,resources,routes,tests} .
cp ../<this-folder>/public/favicon.svg public/favicon.svg
cp ../<this-folder>/{composer.json,package.json,vite.config.js,postcss.config.js,tailwind.config.js,phpunit.xml,.env.example,.gitignore} .

# 3. Install
composer install
npm install

# 4. Env
cp .env.example .env
php artisan key:generate
# Edit .env: DB_*, AFRO_SMS_*, CHAPA_*, APP_URL, APP_LOCALE=am

# 5. DB
php artisan migrate
php artisan db:seed             # demo: hiwot@boleprimary.et / changeme123

# 6. Run
npm run build
php artisan serve

# 7. Test
php artisan test
```

## Production checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`
- [ ] `php artisan key:generate`
- [ ] Real `DB_*` credentials
- [ ] `AFRO_SMS_API_KEY` + `AFRO_SMS_SENDER` + `AFRO_SMS_IDENTIFIER_ID`
- [ ] `CHAPA_SECRET_KEY` + `CHAPA_WEBHOOK_SECRET`
- [ ] `APP_URL=https://your-domain.et`
- [ ] Webhook URL set in Chapa dashboard → `https://your-domain.et/api/webhooks/chapa`
- [ ] `php artisan config:cache route:cache view:cache` after every deploy
- [ ] HTTPS enforced (cookies use `secure` flag in production env)
- [ ] `chmod -R ug+w storage bootstrap/cache`
- [ ] Daily DB backup via cron (`mysqldump`)

## Deploy: cPanel one-click Laravel

```bash
# After cPanel → Setup Laravel App, in SSH:
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache route:cache view:cache
npm ci && npm run build
php artisan storage:link
```

Updates: `git pull && composer install --no-dev && php artisan migrate --force && npm ci && npm run build && php artisan optimize`

## Architecture

- **Custom session middleware** (`AuthSchool`) — reads our `tmh_session` cookie, joins sessions ⨝ users ⨝ schools in one query, injects `$me` + class scope + UI lang into every authed request.
- **Class scope cookie** (`tmh_class`) — middleware decides which class is "active"; pages filter by it.
- **Thin controllers, fat services.** `SmsService::send()` is the only place SMS gets sent. `BillingGate::status()` is the only place plan-active is decided. No business logic in controllers.
- **CSRF on by default**, `api/webhooks/*` excluded (Chapa POSTs without a session — auth is HMAC-SHA256 over the raw body).
- **Cookie encryption disabled** for `tmh_session`, `tmh_class`, `tmh_ui_lang`, `tmh-theme` so middleware reads raw values.
- **Trusted proxies** configured globally — `secure` cookies + `https://` URL generation work behind cPanel + Engintron / Cloudflare.

## Verification scripts

```bash
# All SMS templates render in both languages
php artisan test --filter=SmsTemplatesTest

# Dev-mode subscription round-trip (no Chapa key)
# 1. /settings/billing → click Pay
# 2. Redirected to /api/billing/mock-checkout?tx_ref=...
# 3. Returns to /settings/billing?tx_ref=...&mock=1 with success banner
# 4. school.plan = 'school', school.current_period_end = +90 days

# Production subscription (real Chapa)
# 1. Set CHAPA_SECRET_KEY + CHAPA_WEBHOOK_SECRET
# 2. Add webhook URL in Chapa dashboard
# 3. Pay → Chapa POSTs /api/webhooks/chapa → activate() runs

# Dev-mode SMS (no Afro key)
# Saved attendance with absent students writes "[SMS MOCK]" to storage/logs/laravel.log

# Production SMS (real Afro)
# Saved attendance → real Amharic SMS to each absent parent's phone
```

## File map

```
app/
├── Http/
│   ├── Controllers/        ← 12 thin controllers
│   └── Middleware/         ← AuthSchool, Principal, GuestUiLang
├── Models/                 ← 11 Eloquent models with relationships
├── Providers/              ← AppServiceProvider (cookie + HTTPS config)
├── Services/               ← AfroGateway, SmsService, ChapaService, BillingGate
└── Sms/                    ← Templates (14 bilingual), Subjects (EN↔AM)

bootstrap/
├── app.php                 ← middleware wiring + CSRF + trusted proxies
└── providers.php

config/services.php         ← afro + chapa config
database/migrations/        ← 13 migrations
database/seeders/           ← demo school
lang/{am,en}.json           ← 520 i18n keys each
resources/css/app.css       ← Tailwind v4 + design tokens (light + dark)
resources/js/app.js         ← Alpine + theme toggle
resources/views/            ← layouts/, components/, pages
routes/web.php              ← all routes in one file
tests/Feature/              ← SMS template smoke test
```

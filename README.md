# Temhirt — School-to-Parent SMS for Ethiopia

> Mark attendance, record grades, send announcements. Every parent gets it as an Amharic SMS on the phone they already own — no app, no smartphone, no data plan.

Built for Ethiopian primary schools (50–800 students). Production-ready on Plesk / cPanel shared hosting with PHP 8.3+, MySQL 8, AfroMessage for SMS, Chapa + Telebirr for billing.

**Selling Temhirt to a school?** → [`docs/SALES.md`](docs/SALES.md) has the value prop, pricing, demo playbook, objection-handling, and onboarding checklist. Send it to a sales hire on day one.

---

## Stack

- **Laravel 12** + **PHP 8.3**
- **MySQL 8** (production) / **SQLite in-memory** (tests)
- **Tailwind v4** + **Alpine.js** — server-rendered Blade, progressive enhancement, no Livewire / Inertia
- **AfroMessage** (SMS) + **Chapa** (billing). Both pluggable behind interfaces.
- **Larastan** + **Pint** + **PHPUnit** as the quality gate

## One-shot setup

```bash
git clone <repo> temhirt && cd temhirt
composer install
npm ci && npm run build
cp .env.example .env
php artisan key:generate
php artisan migrate --seed       # seeds a demo school + super-admin
php artisan serve                # http://localhost:8000
```

Demo login: `hiwot@boleprimary.et / changeme123` (principal, full feature set).

## Local quality gate

```bash
composer check        # pint --test + phpstan + phpunit (the same gate CI runs)
composer fix          # apply formatting, then check
composer setup-hooks  # one-time: pre-push hook so `git push` runs `composer check` first
```

## Production deploy (Plesk / cPanel)

```bash
./deploy.sh                  # idempotent; runs migrate + asset build + opcache reset + caches
./deploy.sh --skip-assets    # back-end-only changes, faster
```

The script enforces `APP_DEBUG=false`, refuses placeholder secrets, runs `config:cache route:cache view:cache`, builds assets via `npm ci && npm run build`, and restarts the queue worker.

## What's tunable in `.env` (no code change)

| Key | Default | What it controls |
|---|---|---|
| `BILLING_SCHOOL_PRICE_ETB` | `11500` | Quarter price — propagates to Chapa checkout, landing tile, legal terms, SEO meta |
| `BILLING_TOPUP_1K_PRICE_ETB` | `800` | Top-up bundle price |
| `SMS_SEND_START_TIME` | `06:00` | Daily SMS window start (Addis Ababa). Saves outside the window are deferred (status `scheduled`) and fire when the window opens, not refused. |
| `SMS_SEND_END_TIME` | `17:30` | Daily SMS window end |
| `IDLE_MINUTES` | `60` | Session idle-timeout |
| `SESSION_DAYS` | `30` | Absolute session lifetime |
| `SMS_RETENTION_DAYS` | `90` | How long the audit log keeps each row |

Run `php artisan config:clear` after editing on prod.

## Architecture in 60 seconds

- **Custom `tmh_session` cookie + `sessions` table** — not Laravel's built-in auth. `AuthSchool` middleware reads the cookie, joins session ⨝ user ⨝ school in one query, sets `$me` + `availableClasses` + `activeClass` + `uiLang` on the request.
- **`TenantContext`** — static singleton, set by `AuthSchool`, read by every model with the `BelongsToSchool` trait. Auto-scopes SELECTs to the current school and refuses cross-tenant writes.
- **`SmsService`** — the only place SMS goes out. Handles the daily 06:00–17:30 window (with auto-deferral for after-hours saves), Sunday rest day (deferred to Monday), anti-spam (per-recipient daily cap, type-specific cooldown), billing gate, top-up debit, and the gateway call. Three entry points: `send()` (one-off), `broadcast()` (same body, many recipients, one HTTP call), `sendPerRecipient()` (per-recipient body via `bulkSendPersonalized`, one HTTP call). Engagement-first design: every call to `send()` succeeds with `ok=true` whenever the row can be honoured — either inline or via the scheduler. Hard refusal is reserved for billing-inactive, monthly-cap-hit, anti-spam, and cross-day stale absentee SMS.
- **Scheduled delivery** — SMS that hits the daily quiet gate writes `status='scheduled'` + `scheduled_for=next 06:00`. The `deliver-scheduled-sms` task in `routes/console.php` runs every 5 min during the send window, atomically claims due rows (status: scheduled → pending), and fires the gateway. Re-checks `BillingGate` at delivery time so a school that lapsed between schedule and deliver doesn't get free sends. `SmsService::previewOutcome($type)` returns `'send' | 'defer' | 'skip-stale'` — the single source of truth for queued-job controllers (attendance, announcements) deciding which post-save toast to show.
- **`BillingGate::status()`** — single source of truth for "is this school allowed to send right now?" Memoized per process.
- **Templates registry** (`app/Sms/Templates.php`) — every SMS template + its policy (cooldown, daily-cap bypass, quiet-hours bypass, same-day-only deferral) lives in one file. Adding a new template = one edit.
- **Queues**: SMS broadcasts and per-recipient sends go through `BroadcastAnnouncementSms` + `SendPerRecipientSms` jobs. DB-backed queue, drained by a 1-min `schedule:work` tick.

## Where the surprises live

- `routes/web.php` — every route in one file. `web` middleware group, plus `auth.school` for authed pages, `principal` for principal-only pages, `super.admin` for the platform-admin panel.
- `bootstrap/app.php` — middleware aliases, CSRF exclusions, trusted proxies.
- `app/Providers/AppServiceProvider.php` — the `tmh_session` / `tmh_class` / `tmh_ui_lang` cookies are excluded from `EncryptCookies` so the custom middleware reads raw values.
- `routes/console.php` — every cron is here, including the 1-min queue tick, the every-5-min `deliver-scheduled-sms` task that drains deferred SMS during the send window, the daily SMS retention prune, the billing reminders, and the Chapa stale-checkout cleanup.

## CI

GitHub Actions workflow at `.github/workflows/ci.yml`. On every push to `main` and every PR:
1. Composer install (cached)
2. `php artisan about` smoke test
3. Pint format check
4. Larastan level 5 (with baseline)
5. PHPUnit (78 tests, SQLite `:memory:`)

Runs in ~2 minutes; concurrency-cancels superseded runs.

## Testing

```bash
composer test                              # full suite
./vendor/bin/phpunit tests/Feature/        # feature tests only
./vendor/bin/phpunit --filter=SmsServiceTest::test_sunday_quiet_hours
```

Tests run against SQLite in-memory. `tests/TestCase.php` swaps in a `FakeSmsGateway` so no real HTTP calls happen, calls `$this->withoutVite()` so no built manifest is needed, and clears `BillingGate` + `TenantContext` between tests.

## File map

```
app/
├── Http/
│   ├── Controllers/        — thin (auth/dispatch only); 16 controllers
│   ├── Middleware/         — AuthSchool, Principal, SuperAdmin, GuestUiLang
│   └── Requests/           — AttendanceSaveRequest, StudentStoreRequest, …
├── Jobs/                   — BroadcastAnnouncementSms, SendPerRecipientSms
├── Models/                 — 14 Eloquent models, BelongsToSchool trait
├── Services/
│   ├── BillingGate.php     — plan/cap state, memoized
│   ├── SmsService.php      — gates + dispatch, single source of truth
│   ├── ChapaService.php    — Chapa client + checkout flow
│   └── Sms/                — SmsGateway interface + AfroGateway impl
├── Sms/
│   ├── Templates.php       — 20 bilingual templates + per-template policy
│   └── Subjects.php        — EN ↔ AM subject name translation
└── Support/                — EthiopianPhone, EthiopianDate, TenantContext

config/services.php          — sms, chapa, billing, support, seo, cron, platform
database/migrations/         — 44 migrations
docs/SALES.md                — value prop, demo playbook, onboarding checklist
lang/{am,en}.json            — 1100+ keys each
resources/views/             — Blade pages + components + layouts
routes/web.php               — every web route
routes/console.php           — every scheduled cron + custom artisan command
tests/                       — 13 test files, 78 tests, 312 assertions
.githooks/pre-push           — runs `composer check` before allowing a push
```

## Operational notes

- **Hosting today:** Plesk shared (Silver tier). Fine up to ~25–30 schools; plan to migrate to a small VPS (DigitalOcean Bangalore $6/mo or Telecloud Gold for in-Ethiopia data residency) before that.
- **`.env` permissions on production:** `chmod 600 .env`. Never `644`.
- **Backups:** daily `mysqldump` via cron is your minimum. The SMS audit log is the legally important data.
- **When something breaks:** check `storage/logs/laravel.log`, then `php artisan migrate:status`, then `tail -f storage/logs/laravel-*.log`. Most production issues are env-config issues, not code bugs.

## Contact

- Sales / school onboarding → see [`docs/SALES.md`](docs/SALES.md)
- Technical support → email the address in `services.support.email`

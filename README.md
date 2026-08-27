# Temhirt by Easymaz — School-to-Parent SMS for Ethiopia

> Mark attendance, record grades, send announcements. Every parent gets it as an Amharic SMS on the phone they already own — no app, no smartphone, no data plan.

Built for Ethiopian primary schools (50–800 students). Production-ready on Plesk / cPanel shared hosting with PHP 8.3+, MySQL 8, AfroMessage for SMS, Chapa + Telebirr for billing.

**Selling Temhirt to a school?** → [`docs/SALES.md`](docs/SALES.md) has the value prop, pricing, demo playbook, objection-handling, and onboarding checklist. Send it to a sales hire on day one.

**Onboarding past school #10?** → [`docs/PRODUCTION_READINESS.md`](docs/PRODUCTION_READINESS.md) is a phased punchlist (1→10, 10→25, 25→50, 50→100) of monitoring, backups, hosting migration, and DR work that needs to happen at each gate. Read it before adding the next school in your current band.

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

### Seeded logins (every password is `changeme123`)

| Role | Email | School | Demos |
|---|---|---|---|
| Super admin | `info@easymaz.com` | platform-admin | `/admin` panel — KYC, top-ups, sender IDs, billing levers |
| Principal | `hiwot@boleprimary.et` | Bole Primary | Full principal dashboard — buyer's POV |
| Head teacher | `head@boleprimary.et` | Bole Primary | Homeroom of Grade 4A — daily attendance, class-wide announcements |
| Subject teacher | `teacher@boleprimary.et` | Bole Primary | Math + Science only — constrained subject-teacher view |

**Provisioning a new admin-panel user** (sales hire, ops, founder):

```bash
# Sales role — narrow access (list/create/approve schools + Chapa sandbox toggle)
php artisan admin:create sales@temhirt.com --name='Edelawit Ashagre' --phone=0961012166

# Super-admin — full platform access (sender writes, suspension, top-ups, queue dashboard)
php artisan admin:create founder@easymaz.com --super --name='Founder' --phone=0911555444
```

Defaults to `role=sales` so super-admin requires the explicit `--super` flag (a typo can't accidentally provision full access). Auto-generates a 16-char temp password and prints it once; pass `--password=<value>` to supply your own. The new user lands under `school_id=platform-admin` with phone + email pre-verified, and must enrol TOTP at `/admin/security` on first login — the `admin.staff` middleware refuses every other route until 2FA is set up. Refuses duplicate emails (won't silently rotate someone's password). See `tests/Feature/AdminCreateCommandTest.php` for the full contract.

**The two admin roles**: `super_admin` is the founder — sees and changes everything. `sales` is for onboarding hires — can list, create, approve/reject schools and toggle the Chapa sandbox flag for demos, but is locked out of sender-ID writes, suspension, comp top-ups, plan extensions, school deletion, and the queue dashboard. Both roles share the same admin sidebar (Overview / Schools / Account); sales just sees fewer buttons inside each page.

## Local quality gate

```bash
composer check        # pint --test + phpstan + phpunit (the same gate CI runs)
composer fix          # apply formatting, then check
composer setup-hooks  # one-time: pre-push hook so `git push` runs `composer check` first
```

## Production deploy (Plesk / cPanel)

```bash
ssh prod
cd /var/www/temhirt
git pull
./deploy.sh                  # idempotent; migrate + asset build + caches + queue restart
./deploy.sh --skip-assets    # back-end-only changes; skips npm
```

The script enforces `APP_DEBUG=false`, refuses `__FILL__` placeholder secrets, runs `composer install --no-dev`, builds assets via `npm ci && npm run build`, applies pending migrations, refreshes `config:cache route:cache view:cache`, signals `queue:restart`, and verifies `migrate:status --pending=0` before lifting maintenance mode.

**First-time setup**: first run copies `.env.example` → `.env` and exits. Fill the production secrets, run `php artisan key:generate`, then re-run `./deploy.sh`. `chmod 600 .env`.

### The cron tab (mandatory)

Without one of these, scheduled SMS never delivers, queued broadcasts never run, the "Pending delivery" warning stays forever:

| Mechanism | When to use | Setup |
|---|---|---|
| **External webhook (production default on Plesk)** | Plesk shared / any host that won't run system cron reliably | Set `CRON_TICK_TOKEN=<random>` in `.env`, then [cron-job.org](https://cron-job.org) every 1 min → `https://temhirt.com/internal/cron-tick?token=<token>`. The endpoint runs `schedule:run` in-process so the queue drains without a separate worker daemon. |
| **System cron (SSH)** | Self-managed VPS, real Linux server | `* * * * * cd /var/www/temhirt && php artisan schedule:run >> /dev/null 2>&1` |
| **Plesk Scheduled Task** | Only if cron-job.org isn't an option — Plesk's built-in cron is variable on shared tiers | Tools & Settings → Scheduled Tasks → `php /var/www/temhirt/artisan schedule:run`, every minute |

Once one is live, `schedule:run` invokes the registered tasks: `drain-queue` (1 min — runs `queue:work --stop-when-empty --max-time=20` in-process so no separate worker daemon is needed), `deliver-scheduled-sms` (5 min, 06:00–21:00 Addis), `roll-over-undelivered-sms` (daily 21:01 Addis — bumps undelivered scheduled rows by +24h so evening-push grades retain their 17:00 wall-clock instead of becoming dawn alerts), `billing-reminders` (daily 08:00 Addis), `cancel-stale-checkouts` (hourly), `prune-*` (daily). All defined in `routes/console.php`. See `DEPLOY.md §5` for scaling guidance.

## What's tunable in `.env` (no code change)

| Key | Default | What it controls |
|---|---|---|
| `BILLING_SCHOOL_PRICE_ETB` | `19900` | Quarter price (inclusive of Chapa fee) — propagates to Chapa checkout, landing tile, legal terms, SEO meta |
| `BILLING_TOPUP_1K_PRICE_ETB` | `1750` | Top-up bundle price (inclusive of Chapa fee). Sold as 1,000 messages, credited as 2,000 SMS segments |
| `SMS_SENDER` | _(unset)_ | Platform-default sender ID handed to AfroMessage when no per-school override is set. The admin UI on `/admin/schools` overrides this without touching `.env` (writes to the internal `platform-admin` school row's `sms_sender`); `SMS_SENDER` is the env-driven fallback. **If null at every layer, SmsService refuses every send with `sms.error.senderNotAllocated` instead of letting AfroMessage reject it generically.** |
| `CHAPA_SANDBOX_SECRET_KEY` | _(unset)_ | When set, schools admin-flagged `chapa_sandbox=true` route checkouts through Chapa's TEST keys for sales demos. Production schools never touch these. Pair with `CHAPA_SANDBOX_WEBHOOK_SECRET`. |
| `SMS_URGENT_MIN_INTERVAL_MINUTES` | `10` | Cooldown between urgent per-student SMS sends from the same school. Urgent bypasses the 06:00–21:00 quiet window + per-recipient daily cap, so the rate limit is the abuse guardrail. |
| `SMS_SEND_START_TIME` | `06:00` | Daily SMS window start (Addis Ababa). Saves outside the window are deferred (status `scheduled`) and fire when the window opens, not refused. |
| `SMS_SEND_END_TIME` | `21:00` | Daily SMS window end |
| `SMS_EVENING_PUSH_TIME` | `17:00` | Grade + teacher-note SMS are held until this hour so parents read them when the student is home |
| `IDLE_MINUTES` | `60` | Session idle-timeout |
| `SESSION_DAYS` | `30` | Absolute session lifetime |
| `SMS_RETENTION_DAYS` | `90` | How long the audit log keeps each row |

Run `php artisan config:clear` after editing on prod.

## Architecture in 60 seconds

- **Custom `tmh_session` cookie + `sessions` table** — not Laravel's built-in auth. `AuthSchool` middleware reads the cookie, joins session ⨝ user ⨝ school in one query, sets `$me` + `availableClasses` + `activeClass` + `uiLang` on the request. Admin-staff users (super-admin + sales) skip class loading and tenant scoping via `handleAdminStaff()`.
- **`TenantContext`** — static singleton, set by `AuthSchool`, read by every model with the `BelongsToSchool` trait. Auto-scopes SELECTs to the current school and refuses cross-tenant writes.
- **Two-tier admin permissions** — `super.admin` middleware on the dangerous routes (sender writes, suspension, top-ups, plan extensions, deletion, queue dashboard); `admin.staff` middleware on the shared surface (dashboard, schools list, create, approve/reject KYC, Chapa sandbox toggle, own 2FA + account). The `User::isSales()` and `isAdminStaff()` helpers gate UI conditionally inside Blade. See `tests/Feature/AdminSalesRoleTest.php` for the full 403 boundary contract.
- **`SmsService`** — the only place SMS goes out. Handles the daily 06:00–21:00 window (with auto-deferral for after-hours saves), Sunday rest day (deferred to Monday), evening-push for grade + note types (held until ~17:00 so the parent reads them when the student is home), anti-spam (per-recipient daily cap, type-specific cooldown), billing gate, top-up debit, and the gateway call. Three entry points: `send()` (one-off), `broadcast()` (same body, many recipients, one HTTP call), `sendPerRecipient()` (per-recipient body via `bulkSendPersonalized`, one HTTP call). All three paths use the same deferral logic — engagement-first design: every call succeeds whenever the row can be honoured (now or later). Hard refusal is reserved for billing-inactive, anti-spam, and cross-day stale absentee SMS.
- **Bulk-per-school `deliverDue`** — the every-5-min worker pulls up to 500 due rows, atomically claims them in one batch UPDATE, then groups by school and submits **one bulk gateway call per school** (`bulkSendPersonalized`) instead of N single sends. AfroMessage paces delivery to Ethio Telecom on their side at the carrier's accepted rate, so the worker is no longer the rate limiter. A multi-school evening-push storm (every grade/note across every school converging on 17:00) drains in a single tick. Single-row schools fall through to `/api/send` because the bulk endpoint misbehaves on one-entry payloads.
- **Cap-aware claim** — per-school, `deliverDue` claims only as many rows as `BillingGate::effectiveRemaining` allows (`min(dailyRemaining, monthlyRemaining + topupBalance)`); the rest stays `scheduled` and the daily 21:01 rollover (`rollOverUndelivered`) bumps `scheduled_for` by +24h to retry tomorrow's window. Distinguishes "cap hit" (`paid_monthly_exhausted` → defer) from "plan dead" (`paid_expired` / `trial_expired` / `suspended` → fail rows so the queue doesn't accumulate forever). Top-ups respected end-to-end — successful sends call `chargeTopupOverage` which atomically debits `sms_topup_balance` for the portion past the free monthly bucket.
- **Per-template freshness windows** — `Templates::FRESHNESS_WINDOW_MINUTES_BY_TYPE` declares how long each type stays relevant (12h absent, 48h grade, 24h announce, 72h note/welcome, indefinite for fee/custom). `deliverDue` partitions due rows into fresh + stale BEFORE the per-school claim; stale rows skip directly to `status='skipped'` with reason `Message expired before delivery — past its freshness window`. Bounds the rollover at relevance — no row carries forward past its window — and surfaces "what was missed" cleanly in the audit log.
- **Scheduled delivery + cancel + resend** — after-hours sends write `status='scheduled'` + `scheduled_for=next 06:00`. Both `/sms-log` (per-row) and `/announcements` (bulk-per-announcement) carry a Cancel action — atomic `UPDATE … WHERE status='scheduled'`, so a cancel racing the worker either wins cleanly or returns "Too late" with no rollback. Expired rows get a per-row **Resend** on `/sms-log` (writes a fresh row through the same gates — no bypass) and announcements get a batched **"Send follow-up to N"** that opens the composer pre-filled with the source's body + audience. The original `skipped` row is preserved as audit; the new row's `created_at` is now() so its own freshness window starts fresh. `SmsService::previewOutcome($type)` returns `'send' | 'defer' | 'defer-evening' | 'skip-stale'` — the single source of truth for queued-job controllers deciding which post-save toast to show.
- **Per-status delivery view** — every Announcement carries an aggregate breakdown (✓ delivered · 🕒 scheduled · ⏱ expired · ⊘ cancelled · ⚠ not delivered) read off the per-recipient `SmsMessage.related_id` rows. The `/announcements` list shows live counts, deep-links to the filtered SMS log (`?reason=expired` narrows to the freshness-window subset), and surfaces a "Pending delivery to N parents" warning when no rows exist yet (queue not drained or worker offline) — designed to make a broken cron immediately visible.
- **Queued-SMS dashboard hint** — when the principal hits their daily/monthly cap, rolled-over rows accumulate as `status='scheduled'`. The dashboard surfaces a count ("N message(s) waiting in the queue. Buying a top-up clears them right away.") so the visible UX matches the underlying state — no silent queue, no "I bought a top-up but nothing changed" failure mode.
- **Centralized sender-ID resolution** — `SmsService::resolveSender()` walks per-school → platform-admin row → env in one place. Returns null when nothing's allocated; every SMS path refuses up-front with `sms.error.senderNotAllocated` and logs `[SMS] sender not allocated — refused` instead of letting AfroMessage reject every row generically. Three admin write paths: per-school, bulk, platform-default. All audit through `admin_actions` with reason required.
- **Per-school Chapa sandbox toggle** — `schools.chapa_sandbox` boolean flips a school's checkout flow onto Chapa's TEST keys (`CHAPA_SANDBOX_SECRET_KEY` / `CHAPA_SANDBOX_WEBHOOK_SECRET`). The flag is **frozen onto each Subscription at init time** so an in-flight transaction keeps using the keys it started with even if the school is flipped back to live mid-flow. Webhook signature verification accepts either secret. Used by sales for live demos.
- **Urgent per-student SMS** — `POST /students/{student}/urgent-note` bypasses the 06:00–21:00 quiet window via `Templates::QUIET_HOURS_BYPASS_TEMPLATES`. Same auth as regular notes (principal anywhere, teacher only for assigned students). Rate-limited per school (`SMS_URGENT_MIN_INTERVAL_MINUTES`, default 10) with the anchor on `schools.last_urgent_sms_at` so the gate is one indexed read at compose time.
- **`BillingGate::status()`** — single source of truth for "is this school allowed to send right now?" Memoized per process.
- **Templates registry** (`app/Sms/Templates.php`) — every SMS template + its policy (cooldown, daily-cap bypass, quiet-hours bypass, same-day-only deferral, freshness window) lives in one file. Adding a new template = one edit.
- **Queues**: SMS broadcasts and per-recipient sends go through `BroadcastAnnouncementSms` + `SendPerRecipientSms` jobs. DB-backed queue, drained by an in-process `queue:work --stop-when-empty --max-time=20` fired every minute by `schedule:run` — no separate worker daemon needed.

## Where the surprises live

- `routes/web.php` — every route in one file. `web` middleware group, plus `auth.school` for authed pages, `principal` for principal-only pages, `admin.staff` for super-admin OR sales surfaces, `super.admin` for super-admin-only.
- `bootstrap/app.php` — middleware aliases, CSRF exclusions, trusted proxies.
- `app/Providers/AppServiceProvider.php` — the `tmh_session` / `tmh_class` / `tmh_ui_lang` cookies are excluded from `EncryptCookies` so the custom middleware reads raw values.
- `routes/console.php` — every cron is here, including the 1-min queue tick, the every-5-min `deliver-scheduled-sms` task that drains deferred SMS during the send window, the daily SMS retention prune, the billing reminders, and the Chapa stale-checkout cleanup.

## CI

GitHub Actions workflow at `.github/workflows/ci.yml`. On every push to `main` and every PR:
1. Composer install (cached)
2. `php artisan about` smoke test
3. Pint format check
4. Larastan level 5 (with baseline)
5. PHPUnit (253 tests, SQLite `:memory:`)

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
├── Console/Commands/       — admin:create (super-admin / sales user provisioning)
├── Http/
│   ├── Controllers/        — thin (auth/dispatch only); 16 controllers
│   ├── Middleware/         — AuthSchool, Principal, AdminStaff, SuperAdmin, GuestUiLang
│   └── Requests/           — AttendanceSaveRequest, StudentStoreRequest, …
├── Jobs/                   — BroadcastAnnouncementSms, SendPerRecipientSms
├── Models/                 — 16 Eloquent models, BelongsToSchool trait
├── Services/
│   ├── BillingGate.php     — plan/cap state, memoized
│   ├── SmsService.php      — gates + dispatch, single source of truth
│   ├── ChapaService.php    — Chapa client (live + sandbox keys per-school)
│   └── Sms/                — SmsGateway interface + AfroGateway / NullGateway impls
├── Sms/
│   ├── Templates.php       — 25 bilingual templates + per-template policy
│   └── Subjects.php        — EN ↔ AM subject name translation
└── Support/                — EthiopianPhone, EthiopianDate, TenantContext

config/services.php          — sms, chapa (live + sandbox), billing, support, seo, cron, platform
database/migrations/         — 24 migrations
docs/SALES.md                — value prop, demo playbook, onboarding checklist
lang/{am,en}.json            — 1100+ keys each
resources/views/             — Blade pages + components + layouts
routes/web.php               — every web route
routes/console.php           — every scheduled cron
tests/                       — 253 tests, 1043 assertions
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

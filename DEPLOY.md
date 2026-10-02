# Temhirt — production deployment runbook (Laravel Cloud)

This walks through deploying Temhirt on **Laravel Cloud**. The platform
owns the host mechanics that used to live here — PHP runtime, MySQL,
nginx/SSL, the queue worker, the scheduler, and deploys. You configure
them in the Cloud dashboard, not on a box you SSH into.

> **Migrating off the old Plesk/self-host runbook?** The self-hosted
> setup (nginx vhost, certbot, supervisor, crontab, `deploy.sh`,
> cron-job.org tick) is fully superseded on Cloud — see §9. `deploy.sh`
> stays in the repo only as a self-host fallback; it doesn't run on Cloud.

---

## 0. Prereqs

None on your machine beyond a Laravel Cloud account with the repo
connected. Cloud provisions PHP 8.3+, MySQL 8, Node, and the web server.
The app does no image processing, so no `gd`/`imagick` extension work.

---

## 1. Create the project + environment

1. Cloud dashboard → **New Project** → connect the GitHub repo.
2. Create a **production** environment on the branch you deploy from
   (`main`).
3. Add a **MySQL** database resource to the environment. Cloud injects
   `DB_*` automatically — do **not** set those by hand.

No Redis needed today — cache runs on the database, framework session on
the `cookie` driver (see §3). Redis is the eventual upgrade, not a launch
requirement.

---

## 2. Environment variables

Set these in the Cloud dashboard (**Environment → Variables**), not in a
`.env` file. `DB_*` are injected by the managed database; everything
below is yours to fill. Every value marked below is required for prod.

| Var | Value |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` (NEVER `true` in prod — leaks stack traces + secrets) |
| `APP_URL` | `https://your-domain.com` |
| `APP_KEY` | generate once (`php artisan key:generate --show`) and paste the `base64:…` value |
| `LOG_CHANNEL` | `stderr` (Cloud captures stdout/stderr as logs — see §8) |
| `LOG_LEVEL` | `warning` — not `error`: SMS provider rejections, sender-allocation refusals and admin-alert failures all log at warning |
| `QUEUE_CONNECTION` | **`cloud`** — the managed queue. See §4 |
| `CACHE_STORE` | `database` (NOT `file` — see §3) |
| `SESSION_DRIVER` | `cookie` (NOT `file` — see §3) |
| `SMS_DRIVER` | `afromessage` |
| `SMS_API_KEY` | live AfroMessage API key (JWT — identifier is embedded) |
| `SMS_SENDER` | your registered sender ID (e.g., `TEMHIRT`) |
| `SMS_TIER` | `small` / `medium` / `enterprise` (current AfroMessage plan) |
| `SMS_UNIT_COST_ETB` | `0.345` — price of one billed *segment*, pre-VAT (×1.15 = 0.39675 live rate) |
| `SMS_AVG_SEGMENTS` | `2` — **display only**. Billing reads the per-row `segments` column; this just converts a segment allowance into the message count quoted to schools |
| `CHAPA_SECRET_KEY` | live Chapa secret (`CHASECK-...`, NOT `CHASECK_TEST-...`) |
| `CHAPA_WEBHOOK_SECRET` | live Chapa webhook secret |
| `SUPPORT_EMAIL` | a real inbox you check (default `info@easymaz.com`) |
| `SUPPORT_PHONE` | E.164 format, e.g., `+251911000000` |
| `SESSION_DAYS` | `30` (or tighter for higher-stakes deploys) |
| `IDLE_MINUTES` | `60` (humane for school admin; drop to `30` for tighter security) |
| `INVITE_EXPIRY_HOURS` | `48` — how long a teacher invite link stays usable. It is a bearer credential with no second factor, so this window is the exposure |
| `BILLING_SCHOOL_PRICE_ETB` | `19900` — quarterly school plan price (whole birr, inclusive of Chapa processing fee) |
| `BILLING_TOPUP_1K_PRICE_ETB` | `1750` — one-time top-up bundle price (inclusive of Chapa fee) |
| `BILLING_TRIAL_DAYS` | `14` — free-trial length for new schools |
| `SMS_SEND_START_TIME` | `06:00` — daily SMS window start (Addis Ababa) |
| `SMS_SEND_END_TIME` | `21:00` — daily SMS window end |
| `SMS_EVENING_PUSH_TIME` | `17:00` — grade + teacher-note SMS hold until this hour so parents read them when the student is home |
| `SMS_RETENTION_DAYS` | `90` — how long the SMS audit log keeps each row. Quoted verbatim in the Privacy Policy and DPA, so changing it changes what schools are told |
| `INITIAL_ADMIN_EMAIL` / `INITIAL_ADMIN_PASSWORD` | first-seed super-admin (see §5); set before the first deploy or you get the `info@easymaz.com / changeme123` default |
| `INDEXNOW_KEY` | 32-char hex, see §2.1 (`f84766e3…` is the value generated for local dev; generate a fresh one for prod) |

### 2.1 SEO variables

`APP_URL` is load-bearing beyond routing. Canonical tags, `hreflang`,
`og:url`, and every `<loc>` in `/sitemap.xml` are built from it, and so is
the `Sitemap:` line in `/robots.txt`. Ship the dev default and you get a
valid-looking sitemap full of `http://localhost:8000` URLs — no error, no
indexed pages. It must be the exact canonical origin, `https://`, no
trailing slash.

**Google Search Console** needs no app configuration. Add the site at
[search.google.com/search-console](https://search.google.com/search-console)
as a **Domain** property and verify it with the DNS TXT record it gives
you. That property type covers `http`, `https`, `www` and every subdomain
in one go, where a URL-prefix property covers only the exact prefix — and
it's the only type Search Console offers a DNS method for, which is why
there is no meta tag and no env var here. Leave the TXT record in place
permanently; deleting it un-verifies the property.

Bing is separate and does use a tag — a hardcoded `msvalidate.01` on the
landing page, already in place.

`INDEXNOW_KEY` — instant indexing for Bing / Yandex / Naver / Seznam.
Generate with `php -r "echo bin2hex(random_bytes(16));"`. The value
doubles as the filename served at `/{key}.txt`, which those crawlers fetch
to confirm host ownership, so the route only registers when the key is
set. After a landing-content deploy, push the URL list:

```
php artisan seo:indexnow          # or --dry to inspect the payload
```

Verify the whole env-dependent surface in one shot after any variable
change — it exits non-zero on a blocker, so it works as a release gate:

```
php artisan seo:check
```

---

## 3. Cache & session — do NOT use the `file` driver on Cloud

Cloud runs the app across **multiple ephemeral instances**. Local disk
is per-instance and wiped on every deploy, so `file` cache/session is
actively wrong here — two failure modes:

- **`CACHE_STORE=file`** → the billing-reminder idempotency guard
  (`Cache::has(...)` in `routes/console.php`) can't see a key another
  instance wrote, so a school can get the **same reminder SMS twice**.
  Rate-limit buckets and other cache keys also fragment per instance.
- **`SESSION_DRIVER=file`** → framework sessions (CSRF tokens, flash
  messages) live on one instance; a follow-up request routed to another
  instance fails CSRF validation and form POSTs 419 intermittently.

  > Login itself is unaffected — Temhirt's auth is a **custom** DB-backed
  > session (the `sessions` table + `AuthSchool` middleware), not the
  > framework session store. Only CSRF/flash ride `SESSION_DRIVER`.

Fix — no Redis required:

- **`CACHE_STORE=database`.** Every instance shares one atomic view via
  the `cache` + `cache_locks` tables (migration
  `2026_07_11_000001_create_cache_table.php`). This also backs the
  `->onOneServer()` scheduler locks. Redis is the eventual upgrade for
  throughput, but the database store is correct and needs no new infra.
- **`SESSION_DRIVER=cookie`.** Stateless, instance-safe, no store —
  framework CSRF/flash ride an encrypted client cookie.

  > **Do not** use `SESSION_DRIVER=database`. Its default table is
  > `sessions`, which collides with this app's **custom** `sessions`
  > table (columns `chapa_checkout_until`, `last_activity_at`, …). The
  > `cookie` driver avoids the table entirely.

The `prune-file-cache` / `prune-file-sessions` scheduled tasks in
`routes/console.php` become no-ops off the file driver (they check
`is_dir` and return) — harmless, no change needed.

---

## 4. Queue worker (managed)

The queue handles `BroadcastAnnouncementSms`, `SendPerRecipientSms`, the
urgent per-student note path, deferred after-hours SMS, and a few
cron-driven sweeps. Without a worker draining it, every queued SMS sits
indefinitely.

On Cloud this is a **managed background process**, not a cron tick and
not an in-process drain. In the dashboard (**Compute → Worker / Process**)
add:

```
php artisan queue:work cloud --queue=default --tries=3 --backoff=10
```

- `cloud` is the connection Cloud provisions (SQS-backed) — this is why
  `aws/aws-sdk-php` is a dependency and why Laravel ≥ 12.60.2 is required.
- **Dispatch and worker must agree on `cloud`.** Jobs are dispatched with
  the default connection, so `QUEUE_CONNECTION=cloud` (§2) is what routes
  them onto the queue this worker watches. If prod stays on `database`,
  the worker polls an empty SQS queue and SMS never sends.
- Cloud keeps the process alive, restarts it on crash, and cycles it on
  every deploy — no `queue:restart`, no supervisor, no cron tick.

> There is **no** in-process `queue:work` drain in `routes/console.php`
> anymore. The old Plesk model forked one on each cron tick because the
> host had no shell; under a managed worker that would be a second
> consumer racing for the same jobs. Exactly one worker — the managed
> one.

For local dev (`QUEUE_CONNECTION=database`), run a worker yourself:
`php artisan queue:work` alongside `php artisan serve`.

---

## 5. Build, deploy & seed

Configure both in the environment (dashboard → Settings → Deployments).
Cloud runs them on every push to the environment's branch.

**Build commands** — baked into the image every instance runs:

```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

npm ci --audit false
npm run build

php artisan route:cache
php artisan event:cache
php artisan view:cache
```

**Deploy commands** — run once, just before the release goes live:

```bash
php artisan migrate --force
php artisan db:seed --force        # first deploy only — see note
```

Caches must be built in the build step. Cloud discards anything a
deploy command writes to disk, so caches built there never reach the app.

Don't cache config (`config:cache` / `optimize`). Laravel's Cloud
integration sets the log channel's level from the raw `LOG_LEVEL`
environment variable on every boot, and a cached config skips loading
`.env` — so the level silently falls back to `debug`.

**Seeding**: `db:seed --force` runs `PlatformAdminSeeder`, which is
idempotent — it seeds the platform super-admin once and never overwrites
an existing password on re-run. The demo school (Bole Primary) is
auto-skipped when `APP_ENV=production`. Set `INITIAL_ADMIN_EMAIL` +
`INITIAL_ADMIN_PASSWORD` (§2) **before** the first deploy so the default
`info@easymaz.com / changeme123` credential isn't baked in. Safe to leave
`db:seed --force` in the deploy command permanently (idempotent), or drop
it after the first successful deploy.

Add more admin users any time from a Cloud shell / one-off command:

```bash
php artisan admin:create sales@temhirt.com --name="Name" --phone=0961012166
php artisan admin:create founder@temhirt.com --super --name="Name" --phone=0911000000
```

Defaults to the `sales` role; `--super` for super-admin. First login
forces 2FA enrollment at `/admin/security`.

---

## 6. Scheduler (managed)

Enable the **Scheduler** toggle on the environment's **App** cluster, save,
and redeploy. Cloud invokes `schedule:run` every minute for you — no
crontab, no external pinger. It reads the schedule from
`php artisan schedule:list` at deploy time, so a schedule change needs a
deploy, and it wakes a sleeping (scale-to-zero) environment when a task
is due. Check it's on: `cloud instance:list` → `usesScheduler: true`.

This drives the daily/hourly tasks defined in `routes/console.php`:
prune expired sessions / stale invites / reset tokens / stale drafts,
SMS retention prune (03:00 Africa/Addis_Ababa), billing reminders (08:00),
stale-Chapa-checkout cancel (hourly), deferred-SMS delivery (every 5 min
in the send window), `queue:prune-failed`, and expired database-cache
rows. `deliver-scheduled-sms` running every 5 minutes keeps the
environment awake through the 06:00–21:00 send window.

`->onOneServer()` on each task keeps a single-run guarantee even if Cloud
scales the scheduler across instances — leave it in place. It relies on a
shared cache lock, which is another reason `CACHE_STORE` must be
`database`, not `file` (§3).

---

## 7. Storage retention

**SMS log auto-prunes after 90 days by default.** `sms_messages` is the
fastest-growing table (one row per recipient per send). At ~1,900
SMS/school/month, 90 days × 10 schools is ~57K rows ≈ ~20 MB.

The retention window is quoted verbatim to schools in the Privacy Policy
and the DPA, both of which read it from `services.sms.retention_days`.
Changing the env var changes the published commitment — that is
deliberate, so the two can't drift apart.

Configurable via `SMS_RETENTION_DAYS` (default 90). The prune runs daily
at 03:00 Africa/Addis_Ababa and chunk-deletes (5,000 rows/pass) so a
first run on a year of legacy data doesn't lock the table.

**Other tables auto-prune already** (daily, via the scheduler):
- `sessions` — expired or idle past `IDLE_MINUTES`
- `password_reset_tokens` — expired
- `invites` — stale + expired > 7 days
- `announcements` (drafts only) — > 24h old
- `failed_jobs` — `queue:prune-failed`, > 30 days

**Tables that DON'T auto-prune** (they're the school's record):
`students`, `attendance`, `grades`, `subscriptions`, `schools`, `users`.
Shed academic-record rows only manually, after checking with the school.

**Inspect storage:** `php artisan db:size` (from a Cloud shell) shows each
table's row count + on-disk size + total.

---

## 8. Domains, SSL, logs & backups (managed)

- **Domain + SSL**: add the domain under the environment; Cloud issues
  and renews the certificate. Point your DNS at the target Cloud gives
  you. No nginx vhost, no certbot.
- **Logs**: `LOG_CHANNEL=stderr` streams into Cloud's log viewer. No
  file rotation to manage; there's no persistent `storage/logs` on an
  ephemeral instance.
- **Backups**: the managed MySQL resource is backed up by Cloud — set the
  retention/schedule on the database resource. No `mysqldump` cron.

---

## 9. What the old self-host runbook did — and its Cloud equivalent

| Old (Plesk / self-host) | Cloud |
|---|---|
| nginx vhost + certbot SSL | Domain + auto SSL on the environment (§8) |
| Supervisor `queue:work` daemon | Managed worker process (§4) |
| cron-job.org → `/internal/cron-tick` → `schedule:run` | Scheduler toggle (§6); the route is **removed** |
| In-process `drain-queue` schedule | **Removed** — managed worker drains (§4) |
| `deploy.sh` (down, composer, migrate, cache, `queue:restart`, up) | Deploy commands (§5); Cloud cycles workers itself |
| `mysqldump` nightly cron | Managed DB backups (§8) |
| `CACHE_STORE=file` / `SESSION_DRIVER=file` | `database` / `cookie` (§3) |
| `.env` on host (chmod 600) | Dashboard environment variables (§2) |

`deploy.sh` remains in the repo for anyone running a self-hosted box; it
is inert on Cloud. A self-hosted box runs the scheduler with a system
crontab (`* * * * * php artisan schedule:run`).

---

## 10. Smoke test

After the first deploy:

1. `https://your-domain.com/` — landing page renders
2. `https://your-domain.com/up` — Laravel health endpoint, returns 200
3. `https://your-domain.com/login` — login form
4. Sign in as super-admin (from §2/§5) → land on `/admin` → set up 2FA →
   save recovery codes
5. **Change the super-admin password immediately** in `/admin/account`
   (if you used the default credential)
6. `php artisan school:list-pending` (Cloud shell) → should show 0
7. `php artisan tinker --execute="echo BillingGate::status('demo-school')['state'];"`
   → `paid_active` (only if a demo school exists; skipped in prod seed)
8. Send a test SMS to your own phone:
   ```
   app(SmsService::class)->send('demo-school', 'Test', '0911000111', 'phone_otp', ['code'=>'000000','schoolName'=>'Demo'], 'am')
   ```
   Confirm it arrives — this exercises the whole dispatch → **managed
   worker** → gateway path, so it also proves `QUEUE_CONNECTION=cloud`
   and the worker are wired correctly.
9. Run a real Chapa **live** transaction at the lowest amount allowed
   (~10 ETB). Confirm the webhook arrives + subscription marks paid.

---

## 11. After go-live

- Watch the Cloud log viewer for the first hour
- `php artisan queue:failed` should stay empty
- `https://your-domain.com/admin` shows the SMS-volume readout — watch
  for unexpected spikes
- If anything looks wrong: `php artisan down --render="errors::503"`
  (or Cloud's maintenance toggle) while you fix it

---

## 12. Rollback

Redeploy the previous commit from the Cloud dashboard (**Deployments →
pick a green deploy → Redeploy**), or push a revert to the branch.

Migrations are **not** rolled back automatically. If a migration caused
the problem, `php artisan migrate:rollback --step=1` reverses the last
batch — but **restore from a DB backup if you're unsure**; data loss is
worse than downtime.

---

## Common questions

**A school says they didn't get an SMS.**
Check `Settings → SMS Log` (as the principal) or `/admin/schools/{id}`
(as super-admin) for the row. The `error_message` field tells you why
(quiet hour, billing inactive, gateway error, invalid phone).

**Chapa webhook keeps failing.**
Verify `CHAPA_WEBHOOK_SECRET` matches the Chapa dashboard. The webhook
URL in Chapa must be `https://your-domain.com/api/webhooks/chapa`
(HTTPS, no trailing slash).

**Scheduled tasks aren't running.**
Confirm the Scheduler toggle is on for the environment (§6). Run
`php artisan schedule:list` from a Cloud shell to see what's scheduled
and when each runs next.

**Queued SMS is piling up / not sending.**
Confirm the worker process is running (dashboard → Compute) with command
`queue:work cloud …`, and that `QUEUE_CONNECTION=cloud`. A worker on
`cloud` while dispatch is on `database` (or vice-versa) is the usual
cause — the two must match (§4). Check `php artisan queue:failed` for
jobs that erred out.
# Temhirt — School-to-Parent SMS for Ethiopia

> **Mark attendance. Record grades. Send announcements.** Every parent gets it as an Amharic SMS on the phone they already own. No app, no smartphone, no data plan.

Built for the Ethiopian primary school: 50–800 students, one principal, a few teachers, and 80%+ of parents on a basic phone with no data. Production-ready on any Plesk/cPanel shared host with PHP 8.3+, MySQL 8, Telebirr / Chapa for billing, and AfroMessage for SMS.

---

## For schools (the pitch)

**The problem every school has.** When a kid skips class, when grades come out, when an exam date moves — parents find out late, by word of mouth, or not at all. Phone calls don't scale; printed letters get lost; group chats need smartphones, data, and someone to manage them. Schools end up firefighting: parents calling at 2 PM ("is my kid in school?"), parent-teacher meetings dominated by misunderstandings, fee reminders nobody saw.

**What Temhirt does.** Every event — absence, low grade, holiday change, exam date, fee reminder — turns into a one-line Amharic SMS to the parent's basic phone. Instant. No app. No download. No data. Works on a 200-birr Tecno or a 15-year-old Nokia.

**Why it works in Ethiopia specifically:**
- **No app required.** SMS is the universal denominator. >95% of Ethiopian parents can receive an SMS today.
- **Amharic-first.** Templates render in Amharic by default; English available per-parent. No "translation app" friction.
- **One-click adoption for the school.** Principal logs in, imports the roster from a CSV, marks attendance — SMS goes out the same day. Setup → live in under an hour.
- **Pay in birr, in Ethiopia.** Chapa + Telebirr / CBE / mobile money. No forex, no foreign card, no compliance limbo.

**What the school gets in their first week:**
- Parents stop calling the front office at 11 AM asking if their kid is in class — they already got the SMS at 8:30.
- The "low-grade" parent meeting with two days' warning instead of two days' silence.
- Fee reminders that actually land. Bulk-send to the 30 overdue parents in one click; collection rates measurably move.
- A complete audit trail — every SMS the school ever sent, who sent it, who got it, whether it delivered.

**Who it's NOT for.** Schools below ~50 students don't have the operational pain to justify the cost. Schools that already deploy a custom WhatsApp-group / smartphone-app pipeline have a different solve (and Temhirt's wedge is the >80% of schools that don't).

---

## Pricing

**Trial:** 14 days free, up to 300 SMS, no card required.

**School Pass:** **11,500 ETB / 3 months** (≈ 3,833 ETB/month). Includes:
- Up to 800 active students
- 5,000 SMS / month included
- 1,000 SMS / day hard ceiling (anti-runaway)
- All staff accounts (1 principal + unlimited teachers)
- All features: attendance, grades, announcements, billing reminders, audit log, EC + GC dates, am/en bilingual

**SMS top-up:** **800 ETB for 1,000 extra SMS** (one-time, never expires). For announcement-heavy months.

**No auto-renew.** Each quarter the principal opts in. Stop = service pauses gracefully (1-day grace, then read-only). Data retained for 30 days after stop in case they come back.

**Bigger schools / heavier SMS volume** → custom pricing. Contact `support@temhirt.com`.

The price comes from one config line — `BILLING_SCHOOL_PRICE_ETB` in `.env`. No code change to adjust.

---

## For sales: onboarding playbook

A 30-minute call with a principal usually closes if you hit these five beats in order.

### 1. Open with their pain, not your product (3 min)
> "When a kid skips class, when does a parent typically find out?"

Common answers: end of day, next day, parent-teacher meeting, "they don't." The principal already knows the cost. Don't sell — name the problem in their words.

### 2. Show the SMS land on YOUR phone (5 min)
Log in to your demo account. Click `Dashboard → Send test SMS`. **Your own phone buzzes within 10 seconds, in Amharic, from sender `TEMHIRT`.** Nine times out of ten the principal asks "wait, can you do that for my parents too?" — that's the moment they're sold.

### 3. Show the attendance flow on real data (5 min)
- `Attendance` → toggle 3 students absent → Save
- `SMS Log` → see the three rows with status `sent`, with the actual Amharic body
- Show the parent dashboard's class-day banner ("You marked 3 absent today")

If the principal is in the room with their own roster, even better — pull up `Students → Import CSV` and bring in 20 of their kids' names.

### 4. Show the boring-but-critical stuff (5 min)
Not flashy but moves the deal:
- **Audit log.** Every SMS, ever, who sent it, who received it, status.
- **Quiet hours.** SMS only fires Mon–Sat 06:00–17:30 Addis time. No 11 PM blasts. Sunday: total silence.
- **Caps.** 8 SMS/day per parent maximum, no matter what. They can't accidentally spam.
- **Bilingual.** `Settings → Account → English` shows the same UI in English. Parents pick per-student.

### 5. Pricing in one sentence (2 min)
> "11,500 birr for the term, includes 5,000 SMS a month and up to 800 students. Pay once per quarter via Chapa — Telebirr, CBE, or mobile money. No card, no forex. 14 days free first."

Stop talking. Wait.

### Common objections + the one-line answer

| Objection | Reply |
|---|---|
| *"Parents won't read SMS."* | Open rate on SMS in Ethiopia is ~98% within 4 hours. Compare to your last newsletter. |
| *"My teachers aren't tech-savvy."* | Show them attendance: tap green/red on each name, hit Save. Two buttons, no training. |
| *"What if a parent has no phone?"* | They write the parent_phone field on the school form anyway. If a kid genuinely has no parent phone, the row is skipped silently — never charges, never errors. |
| *"What about data privacy?"* | Show `Legal → Privacy` (Ethiopian Proclamation 1321/2024 compliant). No SMS stored beyond 90 days; parent can request deletion any time. |
| *"What if it breaks during the school day?"* | The SMS gateway (AfroMessage) has 99.9% uptime; we have a backup pinger and a queue worker. If we're ever down longer than 30 min, every school gets a refund-day on their plan. |
| *"I want to try it before paying."* | 14 days free, 300 SMS, no card. They self-serve at `temhirt.et`. |
| *"Why not WhatsApp?"* | WhatsApp needs a smartphone, data, and someone to admin a group. SMS works on every phone in Ethiopia, no admin, no ban risk, no group spam. |
| *"How do I know my parents are getting them?"* | Show the SMS Log filtered to status=delivered. Each row has the AfroMessage delivery receipt. |

### What to send a school after the demo

Three things, nothing else:
1. The trial signup link: `https://temhirt.et/school-sms-ethiopia`
2. The CSV roster template: `Settings → Students → Import → Download template`
3. Your phone number for "stuck on something" (NOT a generic support inbox — Ethiopian schools convert on personal contact, not ticket queues).

### Onboarding checklist (first 24 hours after signup)

- [ ] Principal verifies their phone (OTP SMS — they'll ask, "wait, this is the same SMS my parents will get?" yes)
- [ ] CSV roster imported (1 file, name + parent name + parent phone)
- [ ] First attendance day marked → first absence SMS lands
- [ ] Principal sees the SMS Log and feels the "oh, this actually works" moment
- [ ] At day 7: nudge to add the school logo + sender ID (optional but increases parent open rate)
- [ ] At day 12: pricing reminder, link to `Settings → Billing → Pay now`

Schools that complete steps 1–4 in week one convert at >70%. Schools that only complete step 1 convert at <10%. **The whole funnel is "did they send a real SMS to a real parent in week one."** Build your follow-up around that.

---

## For developers

### Stack

- **Laravel 12** + **PHP 8.3**
- **MySQL 8** (production) / **SQLite in-memory** (tests)
- **Tailwind v4** + **Alpine.js** — server-rendered Blade, progressive enhancement, no Livewire / Inertia
- **AfroMessage** (SMS) + **Chapa** (billing). Both pluggable behind interfaces.
- **Larastan** + **Pint** + **PHPUnit** as the quality gate

### One-shot setup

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

### Local quality gate

```bash
composer check        # pint --test + phpstan + phpunit (the same gate CI runs)
composer fix          # apply formatting, then check
composer setup-hooks  # one-time: pre-push hook so `git push` runs `composer check` first
```

### Production deploy (Plesk / cPanel)

```bash
./deploy.sh            # idempotent; runs migrate + asset build + opcache reset + caches
./deploy.sh --skip-assets   # back-end-only changes, faster
```

The script enforces `APP_DEBUG=false`, refuses placeholder secrets, runs `config:cache route:cache view:cache`, builds assets via `npm ci && npm run build`, and restarts the queue worker.

### What's tunable in `.env` (no code change)

| Key | Default | What it controls |
|---|---|---|
| `BILLING_SCHOOL_PRICE_ETB` | `11500` | Quarter price — propagates to Chapa checkout, landing tile, legal terms, SEO meta |
| `BILLING_TOPUP_1K_PRICE_ETB` | `800` | Top-up bundle price |
| `SMS_SEND_START_TIME` | `06:00` | Daily SMS window start (Addis Ababa) |
| `SMS_SEND_END_TIME` | `17:30` | Daily SMS window end |
| `IDLE_MINUTES` | `60` | Session idle-timeout |
| `SESSION_DAYS` | `30` | Absolute session lifetime |
| `SMS_RETENTION_DAYS` | `90` | How long the audit log keeps each row |

Run `php artisan config:clear` after editing on prod.

### Architecture in 60 seconds

- **Custom `tmh_session` cookie + `sessions` table** — not Laravel's built-in auth. `AuthSchool` middleware reads the cookie, joins session ⨝ user ⨝ school in one query, sets `$me` + `availableClasses` + `activeClass` + `uiLang` on the request.
- **`TenantContext`** — static singleton, set by `AuthSchool`, read by every model with the `BelongsToSchool` trait. Auto-scopes SELECTs to the current school and refuses cross-tenant writes.
- **`SmsService`** — the only place SMS goes out. Handles quiet hours, anti-spam (per-recipient daily cap, type-specific cooldown), billing gate, top-up debit, and the gateway call. Three entry points: `send()` (one-off), `broadcast()` (same body, many recipients, one HTTP call), `sendPerRecipient()` (per-recipient body via `bulkSendPersonalized`, one HTTP call).
- **`BillingGate::status()`** — single source of truth for "is this school allowed to send right now?" Memoized per process.
- **Templates registry** (`app/Sms/Templates.php`) — every SMS template + its policy (cooldown, daily-cap bypass, quiet-hours bypass) lives in one file. Adding a new template = one edit.
- **Queues**: SMS broadcasts and per-recipient sends go through `BroadcastAnnouncementSms` + `SendPerRecipientSms` jobs. DB-backed queue, drained by a 1-min `schedule:work` tick.

### Where the surprises live

- `routes/web.php` — every route in one file. `web` middleware group, plus `auth.school` for authed pages, `principal` for principal-only pages, `super.admin` for the platform-admin panel.
- `bootstrap/app.php` — middleware aliases, CSRF exclusions, trusted proxies.
- `app/Providers/AppServiceProvider.php` — the `tmh_session` / `tmh_class` / `tmh_ui_lang` cookies are excluded from `EncryptCookies` so the custom middleware reads raw values.
- `routes/console.php` — every cron is here, including the 1-min queue tick, the daily SMS retention prune, the billing reminders, and the Chapa stale-checkout cleanup.

### CI

GitHub Actions workflow at `.github/workflows/ci.yml`. On every push to `main` and every PR:
1. Composer install (cached)
2. `php artisan about` smoke test
3. Pint format check
4. Larastan level 5 (with baseline)
5. PHPUnit (65 tests, SQLite `:memory:`)

Runs in ~2 minutes; concurrency-cancels superseded runs.

### Testing

```bash
composer test                              # full suite
./vendor/bin/phpunit tests/Feature/        # feature tests only
./vendor/bin/phpunit --filter=SmsServiceTest::test_sunday_quiet_hours
```

Tests run against SQLite in-memory. `tests/TestCase.php` swaps in a `FakeSmsGateway` so no real HTTP calls happen, and clears `BillingGate` + `TenantContext` between tests.

### File map (high signal)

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
database/migrations/         — 41 migrations
lang/{am,en}.json            — 1100+ keys each
resources/views/             — Blade pages + components + layouts
routes/web.php               — every web route
routes/console.php           — every scheduled cron + custom artisan command
tests/                       — 9 test files, 65 tests, 255 assertions
.githooks/pre-push           — runs `composer check` before allowing a push
```

---

## Operational notes

- **Hosting today:** Plesk shared (Silver tier). Fine up to ~25–30 schools; plan to migrate to a small VPS (DigitalOcean Bangalore $6/mo or Telecloud Gold for in-Ethiopia data residency) before that.
- **`.env` permissions on production:** `chmod 600 .env`. Never `644`.
- **Backups:** daily `mysqldump` via cron is your minimum. The SMS audit log is the legally important data.
- **When something breaks:** check `storage/logs/laravel.log`, then `php artisan migrate:status`, then `tail -f storage/logs/laravel-*.log`. Most production issues in this app are env-config issues, not code bugs.

## Contact

- Sales / school onboarding: see "For sales" above
- Technical support / contributors: open an issue or email the address in `services.support.email`

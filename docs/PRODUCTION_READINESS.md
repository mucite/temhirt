# Production Readiness — Scaling From 1 to 100 Schools

A prioritized punchlist of what to verify, harden, and migrate as Temhirt grows past each school-count gate. Read this before onboarding school #N if N is in the table below; tick items off in PRs as they land.

The architecture (bulk-per-school SMS delivery, cap-aware claim, freshness windows, recovery flows) is ready for 100 schools. The **operational surface** around it is the actual scaling bottleneck — that's what this doc tracks.

---

## TL;DR — the gates

| When | What MUST be done before onboarding the next school in this band |
|---|---|
| Schools **1–10** | This phase 1 list. Most of it is already done; verify in production. |
| Schools **10–25** | Phase 2: monitoring + automated backups. Don't skip. |
| Schools **25+** | Phase 3: VPS migration off Plesk shared. Hard blocker — Plesk Silver chokes around here. |
| Schools **50+** | Phase 4: AfroMessage rate-limit soak test against real production volume. |
| Schools **100+** | Phase 5: DB review, multi-admin roles, documented DR plan. |

---

## Phase 1 — Schools 1–10 (verify, don't build)

The platform is shipped enough for this band. The work here is **confirming production config**, not coding.

- [ ] `.env` on prod has `APP_DEBUG=false` and `APP_ENV=production`. `chmod 600 .env`. Verify via `php artisan about`.
- [ ] All `__FILL__` placeholder secrets replaced. (`./deploy.sh` refuses to run otherwise — confirm it actually refused on the first dry run.)
- [ ] Cron is registered (Plesk panel OR system cron OR external `cron-job.org` → `/internal/cron-tick?token=...`). **Test it works**: edit any announcement to a fake date, verify the deferred SMS lands at the next 06:00 tick.
- [ ] `php artisan schedule:list` shows: `drain-queue` (1 min), `deliver-scheduled-sms` (5 min, 06:00–21:00), `roll-over-undelivered-sms` (daily 21:01), `billing-reminders` (daily 08:00), `cancel-stale-checkouts` (hourly).
- [ ] AfroMessage credentials work end-to-end. Send a test SMS via `Dashboard → Send test SMS` to the founder's own phone. Verify it lands.
- [ ] Chapa webhook is reachable from Chapa's side. Make a real 100 ETB top-up purchase as the founder; verify it lands and `sms_topup_balance` updates.
- [ ] Google Search Console + Bing Webmaster verified (the meta tags are wired; just need to claim the property in their UI and submit `/sitemap.xml`).
- [ ] `INDEXNOW_KEY` set; `php artisan seo:indexnow` runs without error.
- [ ] `GOOGLE_VERIFICATION` set in `.env` and rendered on `/`.
- [ ] Platform-default sender ID set via `/admin/schools` → "Platform default sender" (not via `.env`, so it's auditable). Set to whatever AfroMessage approved for Easymaz.

**Acceptance**: a school sandbox account can sign up, KYC, pay, send 50+ SMS to real parent numbers, and view delivery in `/sms-log` — all without any human intervention from the platform side.

---

## Phase 2 — Schools 10–25 (monitoring + backups)

This is the band where a silent failure becomes expensive. By the 20th school, a broken cron costs ~16K parents their grade SMS for a day before anyone notices. Don't run blind.

### Monitoring

- [ ] **Error tracking installed.** Sentry, Bugsnag, or Flare. Wire `app/Exceptions/Handler.php` to ship exceptions. Verify by throwing one in dev.
- [ ] **Cron heartbeat.** Add a one-minute ping from `drain-queue` (or its own ping job) to `healthchecks.io` or similar. Alarm if no heartbeat for 5 min — that's a broken cron.
- [ ] **AfroMessage delivery-rate alarm.** If yesterday's `sms_messages.status='sent'` count drops 80% from the 7-day median, the gateway is degraded. Daily script + notification (SMS to ops phone OK, since ops is the founder).
- [ ] **Daily SMS-cost report.** A simple aggregate over `sms_messages` × per-SMS rate, sent to founder's phone every morning. So an unexpected 10× spike from one school is visible day 1.

### Backups

- [ ] **Hourly mysqldump → offsite.** `mysqldump | gzip | rclone copy <s3-or-spaces-bucket>`. Cron entry, retains 7 days hourly + 30 days daily.
- [ ] **Tested restore drill.** Once: take last night's backup, restore to a sandbox DB, run the test suite against it. Document the runbook in `docs/DR.md` (Phase 5 will re-do this).
- [ ] **`.env` and `storage/` separately backed up.** The DB has the audit log; `.env` has the secrets and `storage/app/` has uploaded KYC docs. Don't forget the second one.

### Hardening

- [ ] **Rate-limit `/internal/cron-tick`.** Currently any caller with the token can trigger. Add `throttle:60,1` so even a leaked token can't flood. (One tick per second is far above what cron-job.org sends.)
- [ ] **Login throttle audit.** `auth.login` already throttles; verify the per-IP cap is conservative (≤5/min) and that the lockout extension to 15 min on password-attempt-limiter actually fires.
- [ ] **Chapa webhook idempotency.** Re-process the same webhook 3× in a row in dev. The DB state must be identical after each call. If not, fix.

**Acceptance**: a deliberately broken cron (e.g., `chmod -x artisan` for one minute) triggers an alert within 6 minutes. A `mysqldump` from yesterday restores cleanly into a sandbox DB and the test suite passes against it.

---

## Phase 3 — Schools 25+ (VPS migration)

**Hard blocker.** Plesk Silver tier chokes around 25–30 schools. PHP-FPM connection limits, MySQL connection caps, and shared-host cron reliability all start fraying in this band. Do not push past 25 without migrating.

- [ ] **VPS provisioned.** Recommended: DigitalOcean Bangalore $12/mo (2GB RAM, 50GB SSD) for non-residency-sensitive launches; Telecloud Gold for in-Ethiopia data residency. Document the choice in `docs/HOSTING.md`.
- [ ] **TLS + DNS migrated.** New host, same `temhirt.et` DNS. Use Let's Encrypt + auto-renew.
- [ ] **MySQL 8 with proper config.** `innodb_buffer_pool_size = 1GB`, `max_connections = 200`, `sms_messages` table audited for index usage with `EXPLAIN` on the deliverDue + sms-log queries.
- [ ] **PHP-FPM tuned.** `pm = dynamic`, `pm.max_children = 50`, opcache enabled with `opcache.validate_timestamps=0` for prod (cleared on deploy via `php artisan opcache:clear`).
- [ ] **Real cron, not webhook.** System cron `* * * * * php artisan schedule:run` — webhook tick was a Plesk workaround. Drop it on VPS.
- [ ] **Queue worker as a systemd service.** Not `schedule:work`; a real `queue:work` daemon under systemd with auto-restart on crash.
- [ ] **Deploy script tested on the new host.** `./deploy.sh` runs idempotently from a clean clone.

**Acceptance**: a benchmark — script that simulates 30 schools each sending 50 SMS — completes within 10 minutes with no failed rows and no PHP-FPM 502s.

---

## Phase 4 — Schools 50+ (load test)

Bulk-per-school assumes AfroMessage's downstream pacing absorbs bursts. We have NOT verified what their actual per-second / per-minute rate limit is. Don't onboard the 50th school without a real soak test.

- [ ] **AfroMessage rate-limit verified.** Email AfroMessage support, ask explicitly: "for our tier, what's the per-second / per-minute / per-day cap?" Document in `docs/AFROMESSAGE.md`. Adjust `services.sms.daily_cap` if needed.
- [ ] **Soak test at scale.** A weekday at 17:00, with ~30 schools onboarded:
  - [ ] Pre-seed each school's grade backlog so all 30 schools' evening-push fires at the same 17:00 cron tick
  - [ ] Watch `deliverDue`'s claim/sent/failed counts in real-time
  - [ ] Verify the 17:00 tick + 17:05 tick drain the queue cleanly (no rolling tail past 17:30)
  - [ ] Verify no school's daily cap is exceeded
  - [ ] Verify expired rows from the previous day's rollover are handled correctly
- [ ] **Load test the dashboard.** 30 simultaneous principal logins (`ab` or `wrk`). p95 < 1s. If not, the queries on `BillingGate::status` or `SmsService::smsUsageReadout` need an index review.
- [ ] **Database query plan review.** `EXPLAIN ANALYZE` on the top 5 slowest queries in production logs (enable `slow_query_log` for a week, capture the Pareto worst).
- [ ] **One DB index added if needed.** `sms_messages` already has `(status, scheduled_for)` and `(school_id, status)` — confirm the planner uses them. If `EXPLAIN` shows table scans on a hot path, add the missing index in a migration.

**Acceptance**: a live 30-school 17:00 storm drains within the first two cron ticks (10 min) with zero failed rows, zero 5xx on the dashboard, and verified non-exceedance of any school's daily cap.

---

## Phase 5 — Schools 100+ (DB scaling, multi-admin, DR)

This is where the platform stops being a single-founder operation. Plan ahead.

- [ ] **`sms_messages` retention review.** At 100 schools × 800 students × 30 SMS/day × 90 days = ~200M rows. Decide: keep current retention and accept the table size, or partition by month, or shrink retention to 30 days for `sent` rows and indefinite only for `failed/skipped/expired` (which are tiny and audit-relevant). Document the decision and migration in `docs/DATA_RETENTION.md`.
- [ ] **Multiple super-admin roles.** Today: single `super_admin` user, single founder operating the platform admin panel. Add: `support_agent` role (read-only on `/admin/*`, can't suspend or top-up), `billing_admin` role (can see + modify billing state but not user PII). One migration + one role-check enum.
- [ ] **Documented DR plan.** `docs/DR.md` covers:
  - [ ] What happens if the VPS dies (single-region SPOF). Recovery time target, backup-restore procedure.
  - [ ] What happens if AfroMessage is down for >2 hours. Communication template to schools.
  - [ ] What happens if Chapa is down. Manual top-up workaround.
  - [ ] What happens if `temhirt.et` DNS is hijacked. Account-recovery procedure.
- [ ] **Compliance review.** Ethiopian Personal Data Protection Proclamation 1321/2024 obligations at scale: DPO appointed (founder is fine, but documented), breach response procedure, parent data-deletion request flow tested end-to-end. Already drafted in `legal.dpa.*`; verify it matches what the code actually does.
- [ ] **Per-school sender ID program scaled.** AfroMessage approves sender IDs on a 1-3 week lead time. With 100 schools, you'll have ~50+ unique sender IDs in flight. Workflow: queue them, batch-submit weekly to AfroMessage, track approval state, notify the school when their sender goes live. New `school_sender_requests` table + admin UI.
- [ ] **Onboarding scale.** Self-serve trial works today; KYC verification is manual. At 100 schools, 5 KYC requests/week become a job. Either: hire support, or build a school-uploads-license-photo + super-admin-approves flow with batch UI.

**Acceptance**: a written DR runbook drilled at least once. Compliance docs match the code. Multi-admin role split landed and tested. Sender-ID program in production with at least 5 schools through the workflow.

---

## Always-on — recurring concerns at every scale

These don't fit in a one-time gate; they get re-checked at each phase.

- [ ] **Test coverage stays green.** `composer check` is a pre-push hook. Don't disable it. New features ship with new tests.
- [ ] **Migrations are reversible.** Every `up()` has a working `down()`. Tested before deploy.
- [ ] **No `--no-verify` git pushes.** Pre-push hook runs gates for a reason.
- [ ] **`.env` audited quarterly.** Secrets that should rotate (API keys, app keys) actually rotate. Document last-rotated date in a private gist.
- [ ] **Translation parity.** `lang/am.json` and `lang/en.json` stay symmetric. CI check on key count.
- [ ] **SMS body character economy.** Every new SMS template counts characters in both languages. Multi-segment SMS = real money at 100-school scale.

---

## Off-ramp — when to stop / pivot, not scale

Be honest about signals that say "this isn't working":

- **Schools churn at >30% in the first 90 days** — product/market fit is wrong, not a scaling issue.
- **AfroMessage costs > 60% of revenue** — pricing is wrong, not a scaling issue.
- **Support load > 4 hours/day from the founder** — operational scale is wrong; either price up or hire before adding more schools.
- **Refund rate > 10%** — the demo or onboarding is selling the wrong thing.

If two of these are true at school #50, **stop adding schools** and fix the underlying issue. The platform infrastructure is the easy part; the business model is the harder one.

---

## Maintenance

This doc is a living checklist. Tick items as they land; add new ones as scale exposes new gaps. PR template: when adding an item, reference the school-count gate it applies to and what the acceptance criteria is.

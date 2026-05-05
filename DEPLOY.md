# Temhirt — production deployment runbook

This is the human-readable companion to `deploy.sh`. The script handles
re-deploys (pull, composer, migrate, clear caches, restart workers).
This file walks through the *first* deploy on a fresh host.

---

## 0. Prereqs (one-time on the host)

- PHP 8.3+ with extensions: `pdo_mysql`, `mbstring`, `intl`, `bcmath`, `xml`, `curl`, `zip`, `openssl`, `tokenizer`, `fileinfo`
- MySQL 8 or MariaDB 10.6+
- Composer 2
- Node 20 + npm
- nginx (or Apache) + Certbot for SSL
- Supervisor (queue worker) + cron (scheduler)

The app does no image processing, so `gd`/`imagick` aren't required.

```bash
php -v          # 8.3.x or higher
composer -V     # 2.x
mysql --version # 8.x or MariaDB 10.6+
node -v         # 20.x or higher
```

---

## 1. Database

```sql
CREATE DATABASE temhirt CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'temhirt'@'%' IDENTIFIED BY 'STRONG_PASSWORD_HERE';
GRANT ALL PRIVILEGES ON temhirt.* TO 'temhirt'@'%';
FLUSH PRIVILEGES;
```

Note the host, port, username, password — you'll paste them into `.env` next.

---

## 2. Code + .env

```bash
git clone <repo-url> /var/www/temhirt
cd /var/www/temhirt
cp .env.example .env
nano .env
```

In `.env`, change every line marked `# PROD:` to its production value.
Critical ones:

| Var | Value |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` (NEVER `true` in prod — leaks stack traces + secrets) |
| `APP_URL` | `https://your-domain.com` |
| `APP_KEY` | run `php artisan key:generate` |
| `LOG_LEVEL` | `error` (or `warning`) |
| `LOG_CHANNEL` | `daily` (rotates files) |
| `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | from step 1 |
| `SMS_DRIVER` | `afromessage` |
| `SMS_API_KEY` | live AfroMessage API key (JWT — identifier is embedded) |
| `SMS_SENDER` | your registered sender ID (e.g., `TEMHIRT`) |
| `SMS_TIER` | `small` / `medium` / `enterprise` (current AfroMessage plan) |
| `CHAPA_SECRET_KEY` | live Chapa secret (`CHASECK-...`, NOT `CHASECK_TEST-...`) |
| `CHAPA_WEBHOOK_SECRET` | live Chapa webhook secret |
| `SUPPORT_EMAIL` | a real inbox you check (default `info@easymaz.com`) |
| `SUPPORT_PHONE` | E.164 format, e.g., `+251911000000` |
| `SESSION_DAYS` | `30` (or tighter for higher-stakes deploys) |
| `IDLE_MINUTES` | `60` (humane for school admin; drop to `30` for tighter security) |
| `BILLING_SCHOOL_PRICE_ETB` | `11800` — quarterly school plan price (whole birr, inclusive of Chapa processing fee) |
| `BILLING_TOPUP_1K_PRICE_ETB` | `850` — one-time top-up bundle price (inclusive of Chapa fee) |
| `BILLING_TRIAL_DAYS` | `14` — free-trial length for new schools |
| `SMS_SEND_START_TIME` | `06:00` — daily SMS window start (Addis Ababa) |
| `SMS_SEND_END_TIME` | `21:00` — daily SMS window end |
| `SMS_EVENING_PUSH_TIME` | `17:00` — grade + teacher-note SMS hold until this hour so parents read them when the student is home |
| `SMS_RETENTION_DAYS` | `90` — how long the SMS audit log keeps each row |

Then:

```bash
chmod 600 .env
chown www-data:www-data .env
```

`.env` should be **owner-only** (`600`). On hosts where PHP-FPM runs as
a different user than the file owner (some shared/Plesk setups), fall
back to `chmod 640 .env` with the FPM group as group-owner. Never
commit `.env` and never make it world-readable (`644`).

---

## 3. Build

```bash
composer install --no-dev --optimize-autoloader --no-interaction
npm ci --prefer-offline --no-audit
npm run build
php artisan migrate --force

# Seed ONLY the platform super-admin in production. The demo school
# (Bole Primary) is auto-skipped when APP_ENV=production. Set
# INITIAL_ADMIN_EMAIL + INITIAL_ADMIN_PASSWORD in .env first if you
# don't want the default "info@easymaz.com / changeme123" credential
# baked in.
php artisan db:seed --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

---

## 4. nginx + SSL

`/etc/nginx/sites-available/temhirt`:

```nginx
server {
    listen 80;
    server_name your-domain.com www.your-domain.com;
    return 301 https://your-domain.com$request_uri;
}

server {
    listen 443 ssl http2;
    server_name your-domain.com;
    root /var/www/temhirt/public;
    index index.php;

    # SSL — issued by certbot below
    ssl_certificate     /etc/letsencrypt/live/your-domain.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/your-domain.com/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers HIGH:!aNULL:!MD5;
    ssl_prefer_server_ciphers on;

    client_max_body_size 16M;    # matches post_max_size in php.ini; CSV uploads ≤ 8M, headroom for headers

    add_header X-Robots-Tag "noindex" always;     # remove once you want public SEO
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }
    location ~ /\.(?!well-known) { deny all; }
}
```

```bash
ln -s /etc/nginx/sites-available/temhirt /etc/nginx/sites-enabled/
nginx -t && systemctl reload nginx
certbot --nginx -d your-domain.com -d www.your-domain.com
```

---

## 5. Queue worker

The worker handles `BroadcastAnnouncementSms`, `SendPerRecipientSms`,
and the SMS-bulk dispatch jobs. Without it, every queued SMS sits
indefinitely. After every deploy, `deploy.sh` runs
`php artisan queue:restart` so workers pick up new code at their next
iteration.

### 5a. Linux server with supervisor (preferred)

`/etc/supervisor/conf.d/temhirt-queue.conf`:

```ini
[program:temhirt-queue]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/temhirt/artisan queue:work --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/var/www/temhirt/storage/logs/queue.log
stopwaitsecs=3600
```

`numprocs=2` gives you two parallel workers — doubles bulk-SMS
throughput on a 300-recipient broadcast with zero code change. Bump
to 4 once you're past 50 schools and the queue depth on the admin
dashboard regularly exceeds 100. Each worker holds its own DB
connection; check `services.sms.daily_cap` doesn't trip you with the
extra concurrency.

```bash
supervisorctl reread
supervisorctl update
supervisorctl start temhirt-queue:*
```

### 5b. Plesk (no supervisor access)

Plesk doesn't expose `supervisord` to tenants — use **Plesk → Domains
→ temhirt.et → Scheduled Tasks** (cron wrapper) instead. The pattern
is a 1-minute cron that runs `queue:work` with a short `--max-time`
and an exclusive flock so a previous tick can't be doubled up.

**Worker 1** — Scheduled Task, every 1 minute:

```bash
flock -n /tmp/temhirt-queue-1.lock -c "cd /data/dom/temhirt.et/httpdocs && /opt/plesk/php/8.3/bin/php artisan queue:work --sleep=1 --tries=3 --max-time=60 --max-jobs=200 >> storage/logs/queue.log 2>&1"
```

The `flock -n` makes the next tick a no-op when the previous one is
still running; `--max-time=60` makes the worker exit cleanly at the
top of each minute; `--max-jobs=200` is a memory-leak safety net so
no one job's allocations linger forever.

**Worker 2** (only when queue depth justifies it) — second
Scheduled Task, **identical command** but a different lock file:

```bash
flock -n /tmp/temhirt-queue-2.lock -c "cd /data/dom/temhirt.et/httpdocs && /opt/plesk/php/8.3/bin/php artisan queue:work --sleep=1 --tries=3 --max-time=60 --max-jobs=200 >> storage/logs/queue.log 2>&1"
```

Two locks → two parallel workers → ≈2x bulk-SMS throughput. Each tick
is independent; `queue:restart` still works (the in-flight worker
sees the cache flag and exits cleanly at job boundary).

To verify a worker is running: `ps -ef | grep "queue:work"` from SSH.
You should see one process per active lock. If both locks are stuck
(rare — only happens if the PHP process is OOM-killed mid-tick), `rm
/tmp/temhirt-queue-*.lock` and the next minute kicks fresh.

**Don't** schedule the same lock file twice. **Don't** drop `flock`
— two unlocked ticks racing on the same job table leads to
double-claim attempts and noisy retry loops.

---

## 6. Scheduler (cron)

```bash
sudo crontab -u www-data -e
```

Add:

```
* * * * * cd /var/www/temhirt && php artisan schedule:run >> /dev/null 2>&1
```

This single line drives the daily tasks: prune expired sessions, prune
stale invites, prune stale drafts, billing reminders (8am
Africa/Addis_Ababa), and `queue:prune-failed`.

---

## 6.5. Storage retention

**SMS log auto-prunes after 90 days by default.** `sms_messages` is
the fastest-growing table (one row per recipient per send). At 1,900
SMS/school/month, 90 days × 10 schools is ~570K rows ≈ 200 MB.

Configurable via `SMS_RETENTION_DAYS` in `.env` (default 90). Bump to
365 if your privacy policy or contracts require it (and you have the
disk to back it). The prune runs daily at 03:00 Africa/Addis_Ababa
and chunk-deletes (5,000 rows per pass) so a first run on a year of
legacy data doesn't lock the table.

**Other tables auto-prune already**:
- `sessions` — daily, expired or idle past `IDLE_MINUTES`
- `password_reset_tokens` — daily, expired
- `invites` — daily, stale + expired > 7 days
- `announcements` (drafts only) — daily, > 24h old
- `failed_jobs` — daily via Laravel's `queue:prune-failed`, > 30 days

**Tables that DON'T auto-prune** (they're the school's record):
- `students`, `attendance`, `grades`, `subscriptions`, `schools`, `users`

If you ever need to shed academic-record rows (e.g., 5-year-old
attendance for a graduated student), do it manually in tinker after
checking with the school. Don't auto-delete student data.

**Inspect storage at any time:**
```bash
php artisan db:size
```
Shows each table's row count + on-disk size + total. Run before/after
deploys to spot unexpected growth.

## 7. Backups

`/usr/local/bin/temhirt-backup.sh` — runs nightly via cron:

```bash
#!/usr/bin/env bash
set -euo pipefail

DEST=/var/backups/temhirt
DATE=$(date +%F)
mkdir -p "$DEST"

# Read DB creds from .env without exposing them in the cron log.
source <(grep -E '^DB_(DATABASE|USERNAME|PASSWORD|HOST|PORT)=' /var/www/temhirt/.env | sed 's/^/export /')
mysqldump \
  --host="$DB_HOST" --port="${DB_PORT:-3306}" \
  --user="$DB_USERNAME" --password="$DB_PASSWORD" \
  --single-transaction --routines --triggers \
  "$DB_DATABASE" | gzip > "$DEST/${DB_DATABASE}-${DATE}.sql.gz"

# Keep 14 daily backups, delete older.
find "$DEST" -name "*.sql.gz" -mtime +14 -delete
```

```bash
chmod 750 /usr/local/bin/temhirt-backup.sh
```

Cron line:

```
30 2 * * * /usr/local/bin/temhirt-backup.sh
```

If the host has rsync/rclone access to off-site storage (Backblaze B2,
S3, even a second VPS), tail this with an `rclone copy "$DEST"
remote:temhirt-backups/` line so a host failure doesn't lose the data.

---

## 8. Smoke test

After everything's up:

1. `https://your-domain.com/` — landing page renders
2. `https://your-domain.com/up` — Laravel health endpoint, returns 200
3. `https://your-domain.com/login` — login form
4. Sign in as super-admin (`info@easymaz.com / changeme123`) → land on `/admin` → set up 2FA → save recovery codes
5. **Change the super-admin password immediately** in `/admin/account`
6. `php artisan school:list-pending` from the host → should show 0
7. `php artisan tinker --execute="echo BillingGate::status('demo-school')['state'];"` → `paid_active`
8. Send a test SMS to your own phone via `php artisan tinker`:
   ```
   app(SmsService::class)->send('demo-school', 'Test', '0911000111', 'phone_otp', ['code'=>'000000','schoolName'=>'Demo'], 'am')
   ```
   Confirm it arrives.
9. Run a real Chapa **live** transaction at the lowest amount they allow (~10 ETB). Confirm webhook arrives + subscription marks paid.

---

## 9. After go-live

- Watch `storage/logs/laravel-*.log` for the first hour
- `php artisan queue:failed` should stay empty
- `https://your-domain.com/admin` shows the SMS-volume readout — refresh occasionally, watch for unexpected spikes
- If anything looks wrong: `php artisan down --render="errors::503"` to put up the maintenance page while you fix it

## 10. Rollback

A bad deploy can be rolled back by:

```bash
git reset --hard <previous-commit>
./deploy.sh
```

Migrations are not rolled back automatically. If a migration was
problem-causing, `php artisan migrate:rollback --step=1` will reverse
the last batch — but **always restore from a backup if you're unsure**;
data loss is worse than downtime.

---

## Common questions

**A school says they didn't get an SMS.**
Check `Settings → SMS Log` (as the principal) or `/admin/schools/{id}` (as
super-admin) for the row. The `error_message` field tells you why
(quiet hour, billing inactive, gateway error, invalid phone).

**Chapa webhook keeps failing.**
Verify `CHAPA_WEBHOOK_SECRET` in `.env` matches what's in the Chapa
dashboard. The webhook URL in Chapa must be
`https://your-domain.com/api/webhooks/chapa` (HTTPS, no trailing slash).

**Cron isn't running daily tasks.**
Check `crontab -u www-data -l`. The line must be present and
`schedule:run` must execute every minute. Run
`php artisan schedule:list` to see what's scheduled and when each
runs next.

**Queue worker is dead.**
`supervisorctl status temhirt-queue:*`. If FATAL, check
`storage/logs/queue.log` for the cause — usually a missing env var or a
bad migration. Restart with `supervisorctl restart temhirt-queue:*`.

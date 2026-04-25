#!/usr/bin/env bash
#
# Temhirt deploy — run on the production host AFTER pulling new code.
#
# Usage:
#   ./deploy.sh                 # normal deploy
#   ./deploy.sh --skip-assets   # skip npm install/build (back-end-only changes)
#   ./deploy.sh --no-maintenance# skip artisan down/up (e.g. during first deploy)
#
# Re-runnable: every step is idempotent, so a half-failed deploy can be
# fixed and re-run safely. `set -e` aborts on the first failure.

set -euo pipefail

# ── Args ─────────────────────────────────────────────────────────────────
SKIP_ASSETS=0
USE_MAINTENANCE=1
for arg in "$@"; do
  case "$arg" in
    --skip-assets)    SKIP_ASSETS=1 ;;
    --no-maintenance) USE_MAINTENANCE=0 ;;
    *) echo "Unknown arg: $arg" >&2; exit 64 ;;
  esac
done

# ── Resolve the project root (this script's directory) ─────────────────
cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")"

step() { printf '\n\033[1;36m▸ %s\033[0m\n' "$*"; }
ok()   { printf '\033[1;32m  ✓ %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m  ⚠ %s\033[0m\n' "$*"; }

# ── Sanity ──────────────────────────────────────────────────────────────
[ -f artisan ]      || { echo "artisan not found — wrong directory?" >&2; exit 1; }
[ -f .env.example ] || { echo ".env.example template missing — should be in the repo" >&2; exit 1; }

# First deploy: seed .env from the committed template, bail out so the
# operator can flip the PROD-marked lines and fill secrets before
# continuing. Idempotent — if .env already exists we leave it alone.
#
# An operator who keeps a host-only `.env.prod` (gitignored) with the
# real prod values can use that as the seed instead.
if [ ! -f .env ]; then
  if [ -f .env.prod ]; then
    step "Seeding .env from host's .env.prod"
    cp .env.prod .env
    ok ".env created from host-side .env.prod"
  else
    step "Seeding .env from .env.example"
    cp .env.example .env
    ok ".env created from committed template"
    echo
    echo "Next: open .env on the host and apply every PROD: change in the"
    echo "comments — switch APP_ENV, APP_DEBUG, APP_URL, LOG_LEVEL, plus"
    echo "fill DB_PASSWORD, SMS_API_KEY, SMS_IDENTIFIER_ID, CHAPA_SECRET_KEY,"
    echo "CHAPA_WEBHOOK_SECRET. Then re-run ./deploy.sh."
    echo
    echo "Generate APP_KEY now if needed:"
    echo "  php artisan key:generate"
    exit 0
  fi
fi

# Generated key required.
grep -q '^APP_KEY=base64' .env || { echo "APP_KEY is empty — run 'php artisan key:generate'" >&2; exit 1; }

# Refuse to deploy if any placeholder secret is still in .env.
if grep -q '__FILL__' .env || grep -q '__FILL_DOMAIN__' .env; then
  echo "Refusing to deploy — .env still contains __FILL__ placeholders." >&2
  echo "Lines that need real values:" >&2
  grep -n 'FILL' .env >&2 || true
  exit 1
fi

grep -q '^APP_DEBUG=false' .env || warn "APP_DEBUG is not 'false' — recommended for production"
grep -q '^APP_ENV=production' .env || warn "APP_ENV is not 'production'"

# ── Maintenance mode (optional) ────────────────────────────────────────
if [ "$USE_MAINTENANCE" = "1" ]; then
  step "Entering maintenance mode"
  # `--render` shows the 503 page; `--retry=15` gives load balancers a hint.
  php artisan down --render="errors::503" --retry=15 || true
  ok "Maintenance on — site shows the 503 page"
  trap 'echo "Bringing site back up after error…"; php artisan up || true' EXIT
fi

# ── Composer ───────────────────────────────────────────────────────────
step "Installing PHP dependencies"
composer install --no-dev --optimize-autoloader --no-interaction
ok "vendor/ in sync"

# ── Frontend assets ────────────────────────────────────────────────────
if [ "$SKIP_ASSETS" = "0" ]; then
  step "Building frontend assets"
  npm ci --prefer-offline --no-audit
  npm run build
  ok "public/build/ rebuilt"
else
  warn "Skipping asset build (--skip-assets)"
fi

# ── Database ───────────────────────────────────────────────────────────
step "Running migrations"
php artisan migrate --force --no-interaction
ok "schema in sync"

# ── Config / routes / views cache ──────────────────────────────────────
# Order matters: clear before cache so stale entries don't poison fresh ones.
step "Refreshing caches"
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
ok "caches rebuilt"

# ── Restart background workers ─────────────────────────────────────────
step "Signalling queue workers to restart"
# `queue:restart` sets a flag that workers pick up after the current job —
# graceful for long-running jobs, instant for idle workers.
php artisan queue:restart
ok "workers will pick up new code on next loop"

# ── Sanity check ───────────────────────────────────────────────────────
step "Verifying database connectivity"
php artisan migrate:status --pending=0 >/dev/null 2>&1 || {
  echo "migrate:status failed — investigate before bringing site up" >&2
  exit 1
}
ok "database reachable"

# ── Bring the site back up ─────────────────────────────────────────────
if [ "$USE_MAINTENANCE" = "1" ]; then
  step "Leaving maintenance mode"
  php artisan up
  ok "site live"
  trap - EXIT
fi

printf '\n\033[1;32m✓ Deploy complete.\033[0m\n'

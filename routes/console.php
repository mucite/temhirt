<?php

use App\Http\Controllers\LandingController;
use App\Models\Announcement;
use App\Models\Invite;
use App\Models\PasswordResetToken;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\ChapaService;
use App\Services\SmsService;
use App\Support\TenantContext;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// admin:create lives in app/Console/Commands/AdminCreate.php. The
// inline-signature variant tripped Symfony Console's parser on its
// option descriptions; the class form is more robust + testable.

/*
|--------------------------------------------------------------------------
| Scheduled cleanup
|--------------------------------------------------------------------------
| Auth-adjacent tables grow forever if we don't prune. Each task is small,
| safe, and idempotent. On Laravel Cloud the App cluster's Scheduler toggle
| runs `schedule:run` every minute (DEPLOY.md §6); locally, run
| `php artisan schedule:work`.
*/

// Expired sessions — past `expires_at` (absolute) OR idle past the
// configured idle window. AuthSchool deletes on hit; this catches the
// rows that never get hit again (user closed the tab and walked away).
//
// Sessions in active Chapa-checkout grace are spared even if their
// last_activity_at is past idle — otherwise this cron would race with a
// principal still finishing payment off-site and they'd return to /login.
Schedule::call(function () {
    $idle = (int) config('auth.idle_minutes', 30);
    SessionRow::where(function ($q) use ($idle) {
        $q->where('expires_at', '<', now())
            ->orWhere(function ($q2) use ($idle) {
                $q2->where('last_activity_at', '<', now()->subMinutes($idle))
                    ->where(function ($q3) {
                        $q3->whereNull('chapa_checkout_until')
                            ->orWhere('chapa_checkout_until', '<=', now());
                    });
            });
    })->delete();
})->daily()->name('prune-expired-sessions')->onOneServer();

// Expired invites that were never accepted or cancelled — keep recently
// expired ones (within 7 days) for support visibility, prune older ones.
// Cancelled invites are kept for the audit trail.
Schedule::call(function () {
    Invite::whereNull('accepted_at')
        ->whereNull('cancelled_at')
        ->where('expires_at', '<', now()->subDays(7))
        ->delete();
})->daily()->name('prune-stale-invites')->onOneServer();

// Password reset tokens — short-lived (30 minutes), no audit reason to
// keep them once expired.
Schedule::call(function () {
    PasswordResetToken::where('expires_at', '<', now()->subDay())->delete();
})->daily()->name('prune-reset-tokens')->onOneServer();

// Expired cache rows and locks. The database cache only removes an expired row when that key is read
// again, so one-off keys stay forever; this sweeps them, and only them. See PruneExpiredCache.
Schedule::command('cache:prune-expired')->daily()->name('prune-expired-cache')->onOneServer();

// Stale announcement drafts — anything still in 'draft' status after 24h
// was abandoned. Pruning keeps the table clean so the index/dedupe
// queries don't drag a year of orphans.
Schedule::call(function () {
    TenantContext::runWithout(function () {
        Announcement::where('status', 'draft')
            ->where('created_at', '<', now()->subDay())
            ->delete();
    });
})->daily()->name('prune-stale-drafts')->onOneServer();

// SMS retention. The window is services.sms.retention_days, and the
// Privacy Policy and DPA quote that same value back to schools — the two
// must never disagree, which is why the number lives in config rather
// than being written into either the code or the copy. Anything older is
// liability without value (the school can't act on a 2-year-old SMS, and
// parents can request deletion under Proclamation 1321/2024).
//
// This is also the BIG storage win: at ~1,900 SMS/school/month, the 90-day
// default caps a 10-school deployment at ~57,000 rows ≈ ~20MB. Without
// pruning, the table grows linearly forever. Raise SMS_RETENTION_DAYS for
// schools whose contracts require a longer window.
Schedule::call(function () {
    TenantContext::runWithout(function () {
        $days = (int) config('services.sms.retention_days');
        $cutoff = now()->subDays($days);
        // Chunk-delete so a long-running first-run on a year of data
        // doesn't lock the table or run out of memory.
        do {
            $deleted = SmsMessage::where('created_at', '<', $cutoff)
                ->limit(5000)->delete();
        } while ($deleted >= 5000);
    });
})->dailyAt('03:00')->timezone('Africa/Addis_Ababa')
    ->name('prune-old-sms')->onOneServer();

/*
|--------------------------------------------------------------------------
| Subscription lifecycle reminders
|--------------------------------------------------------------------------
| Daily 8am Africa/Addis_Ababa: SMS to the principal of any school whose
| subscription or trial is about to (or just did) end. Each school hits
| each window exactly once — the cron runs once per day, the windows are
| 24h-wide, the templates are different so no duplicate body lands.
*/
Schedule::call(function () {
    TenantContext::runWithout(function () {
        Log::info('[BILLING REMINDERS] start');

        // 1) Paid plans expiring in ~24-36h → "ends tomorrow" SMS.
        // The window is 24h wide so a daily run picks up each plan once.
        $expSoonStart = now()->addHours(12);
        $expSoonEnd = now()->addHours(36);
        $paidEnding = School::where('plan', '!=', 'trial')
            ->whereBetween('current_period_end', [$expSoonStart, $expSoonEnd])
            ->get(['id', 'name']);
        foreach ($paidEnding as $school) {
            sendBillingReminder($school, 'sub_expiring_soon');
        }

        // 2) Paid plans that JUST expired (within the last 24h) — they're
        // in grace today, ping the principal: "pay today or service pauses
        // tomorrow." Look for current_period_end in [now-24h, now].
        $graceStart = now()->subHours(24);
        $graceEnd = now();
        $inGrace = School::where('plan', '!=', 'trial')
            ->whereBetween('current_period_end', [$graceStart, $graceEnd])
            ->get(['id', 'name']);
        foreach ($inGrace as $school) {
            sendBillingReminder($school, 'sub_in_grace');
        }

        // 3) Trials ending tomorrow.
        $trialsEnding = School::where('plan', 'trial')
            ->whereBetween('trial_ends_at', [$expSoonStart, $expSoonEnd])
            ->get(['id', 'name']);
        foreach ($trialsEnding as $school) {
            sendBillingReminder($school, 'trial_ending_soon');
        }
    });
})->dailyAt('08:00')->timezone('Africa/Addis_Ababa')
    ->name('billing-reminders')->onOneServer();

// Helper used by the reminder cron above. Idempotent within a 23h window:
// if the same school+template combo has been sent in the last day, skip.
if (! function_exists('sendBillingReminder')) {
    function sendBillingReminder(School $school, string $template): void
    {
        $principal = User::where('school_id', $school->id)
            ->whereIn('role', ['principal', 'admin'])
            ->whereNull('deactivated_at')
            ->orderBy('created_at')
            ->first();
        if (! $principal || (! $principal->phone && ! $school->phone)) {
            return;
        }

        // Idempotency: don't double-send if today's run hit a school that
        // yesterday's run already covered (window edges overlap). The
        // previous version did a `body LIKE '%school_name%'` substring
        // scan over recent sms_messages — fine today, slow once that
        // table grows into millions of rows. A cache key per
        // (school, template) is O(1) and never degrades.
        $cacheKey = "billing-reminder:{$template}:{$school->id}";
        if (Cache::has($cacheKey)) {
            return;
        }

        // Mark sent BEFORE the gateway call so a transient SMS-provider
        // failure can't trigger a duplicate on the next cron tick — the
        // attempt is recorded regardless. The 23-hour TTL guarantees the
        // next day's run can fire if the calendar has actually advanced.
        Cache::put($cacheKey, true, now()->addHours(23));

        // Sent from the platform account, not the school's: the reminder
        // must not depend on the plan it's warning about. A trial school
        // that had used its allowance — the likeliest buyer — never got
        // "trial ending", and a capped paid school never got "expiring".
        // It also no longer spends the school's own segments.
        $sms = app(SmsService::class);
        $sms->send(
            'platform-admin',
            $principal->name,
            $principal->phone ?? $school->phone,
            $template,
            [
                'name' => explode(' ', $principal->name)[0] ?? $principal->name,
                'schoolName' => $school->name,
            ],
            'am',
            $school->id,
            $principal->id,
        );
    }
}

// Pending Chapa checkouts whose hosted link has expired. Chapa keeps the
// hosted /checkout/<id> page alive for roughly an hour; after that the URL
// 404s and the row can never be paid. Mark it cancelled so the billing
// history shows the right outcome and so startCheckout doesn't hand a
// teacher a dead URL on resume. Runs hourly to match the TTL.
Schedule::call(function () {
    TenantContext::runWithout(function () {
        $n = app(ChapaService::class)->cancelStalePendings();
        if ($n > 0) {
            Log::info('[CHAPA] cancelled stale pendings', ['count' => $n]);
        }
    });
})->hourly()->name('cancel-stale-checkouts')->onOneServer();

// The queue is drained by a dedicated long-lived worker, NOT by this
// scheduler. On Laravel Cloud that's a managed background process
// running `queue:work cloud --queue=default` (see DEPLOY.md §4); in
// local dev, run `php artisan queue:work` alongside `serve`.
//
// There is deliberately NO in-process `queue:work` drain here anymore.
// The old Plesk model forked one via Artisan::call on every cron tick
// because the host had no shell/supervisor. Under a managed worker that
// would be a SECOND consumer on the same queue — two workers racing for
// the same jobs. Keep exactly one worker; let it be the managed one.

// Deliver SMS rows that were deferred by the after-hours quiet gate.
// SmsService::send() writes status='scheduled' + scheduled_for=next 06:00
// when an after-hours weekday/Saturday submit can't fire immediately.
// This sweep walks due rows during the send window and pushes them to
// the gateway. Atomic batch claim (status: scheduled → pending) makes
// double-tick races safe. Tenant scope is bypassed inside SmsService so
// one platform-side run can drain every school's backlog.
//
// Hourly, not every five minutes: the database scales to zero after a
// few idle minutes, and a five-minute poll kept it awake all day. Rows
// are scheduled for window open or evening-push open, which get their
// own exact-time runs below; anything that becomes due in between (a
// resend, a top-up lifting a cap) dispatches DeliverDueSms instead of
// waiting for this sweep.
Schedule::call(function () {
    app(SmsService::class)->deliverDue();
})
    ->hourly()
    ->between('06:00', '21:00')->timezone('Africa/Addis_Ababa')
    ->name('deliver-scheduled-sms')
    ->withoutOverlapping(10)
    ->onOneServer();

// Window open and evening-push open, when they aren't on the hour the
// sweep above already covers.
foreach (['send_window_start' => '06:00', 'evening_push_start' => '17:00'] as $key => $default) {
    $at = (string) config("services.sms.{$key}", $default);
    if (str_ends_with($at, ':00')) {
        continue;
    }
    Schedule::call(function () {
        app(SmsService::class)->deliverDue();
    })
        ->dailyAt($at)->timezone('Africa/Addis_Ababa')
        ->name("deliver-scheduled-sms-{$key}")
        ->withoutOverlapping(10)
        ->onOneServer();
}

// End-of-day rollover. Any row still status='scheduled' with a past
// scheduled_for at 21:01 didn't drain in today's window — bump
// scheduled_for forward by 24h so evening-push grades retain their
// evening-of timing tomorrow instead of arriving as 06:00 dawn alerts.
// Without this, leftover rows would fire at next morning's window-open
// and the parent would read about yesterday's grade over breakfast.
Schedule::call(function () {
    $bumped = app(SmsService::class)->rollOverUndelivered();
    if ($bumped > 0) {
        Log::info('[SMS] rolled over undelivered scheduled rows to tomorrow', ['count' => $bumped]);
    }
})
    ->dailyAt('21:01')->timezone('Africa/Addis_Ababa')
    ->name('roll-over-undelivered-sms')
    ->onOneServer();

// SMS rows stranded in 'pending' by a worker killed mid-send. Hourly —
// a tighter cadence would keep a scale-to-zero environment awake all night.
Schedule::call(function () {
    $n = app(SmsService::class)->failStuckPending();
    if ($n > 0) {
        Log::warning('[SMS] marked stuck pending rows failed', ['count' => $n]);
    }
})->hourly()->name('fail-stuck-pending-sms')->onOneServer();

// Failed jobs older than 30 days. On Cloud the managed queue's failed-job
// store supports pruning, same as the failed_jobs table locally.
Schedule::command('queue:prune-failed', ['--hours' => 720])
    ->daily()->name('prune-failed-jobs')->onOneServer();

// Expired database-cache rows. The database store only deletes a key
// when it's read after expiry, so one-shot keys (rate-limit buckets,
// billing-reminder markers, scheduler mutexes) pile up forever. No-op
// unless the default store is `database` — production's (DEPLOY.md §3).
Schedule::call(function () {
    if (config('cache.stores.'.config('cache.default').'.driver') !== 'database') {
        return;
    }
    $store = config('cache.stores.'.config('cache.default'));
    $connection = DB::connection($store['connection'] ?? null);
    $connection->table($store['table'] ?? 'cache')->where('expiration', '<=', time())->delete();
    $connection->table($store['lock_table'] ?? 'cache_locks')->where('expiration', '<=', time())->delete();
})->daily()->name('prune-expired-cache')->onOneServer();

/*
|--------------------------------------------------------------------------
| KYC review — manual platform-admin commands
|--------------------------------------------------------------------------
| Schools sign up with kyc_status='pending'. They can use trial features
| immediately, but Chapa checkout is gated until a platform admin verifies
| the license number / calls the principal / etc., then runs:
|
|     php artisan school:list-pending
|     php artisan school:verify <id> [--note="reason"]
|     php artisan school:reject <id> --note="reason"
*/

Artisan::command('school:list-pending', function () {
    $rows = School::where('kyc_status', 'pending')->orderBy('created_at')->get();
    if ($rows->isEmpty()) {
        $this->info('No pending schools.');

        return;
    }
    $this->table(
        ['ID', 'Name', 'Region · City', 'License', 'Phone', 'Type', 'Created'],
        $rows->map(fn ($s) => [
            $s->id,
            $s->name,
            trim(($s->region ?? '?').' · '.($s->city ?? '?')),
            $s->license_number ?? '—',
            $s->phone,
            $s->school_type ?? '—',
            optional($s->created_at)->format('Y-m-d') ?? '—',
        ])->all()
    );
})->purpose('List schools awaiting KYC review');

Artisan::command('school:verify {id} {--note=}', function (string $id, SmsService $sms) {
    $s = School::find($id);
    if (! $s) {
        $this->error("No school with id={$id}");

        return 1;
    }
    $s->update([
        'kyc_status' => 'verified',
        'kyc_verified_at' => now(),
        'kyc_notes' => $this->option('note'),
    ]);
    $this->info("Verified: {$s->name}");

    // Same principal notice the admin Verify button sends.
    $result = $sms->sendSchoolVerifiedNotice($s);
    if ($result === null) {
        $this->warn('No principal phone on file — verification SMS not sent.');
    } elseif (! $result['ok']) {
        $this->warn('Verification SMS failed: '.__((string) ($result['error'] ?? 'unknown error')));
    } elseif (! empty($result['deferred'])) {
        $this->info('Verification SMS queued for the next send window.');
    } else {
        $this->info('Verification SMS sent to the principal.');
    }
})->purpose('Mark a school as KYC-verified, unlock Chapa checkout, and text the principal');

/**
 * Storage visibility — `php artisan db:size` shows total DB size + each
 * table's row count and on-disk size. Useful to spot runaway growth
 * before it becomes a host-quota problem.
 *
 * Reads MySQL's information_schema; works on MySQL 8 + MariaDB 10.6+.
 */
Artisan::command('db:size', function () {
    // information_schema is MySQL/MariaDB-only. Say so plainly rather
    // than letting a local SQLite run surface a raw "no such table:
    // information_schema.tables" QueryException.
    $driver = DB::connection()->getDriverName();
    if ($driver !== 'mysql') {
        $this->warn("db:size reads MySQL's information_schema; this connection is '{$driver}'. Nothing to report.");

        return;
    }

    $db = DB::connection()->getDatabaseName();
    // `rows` is a reserved word in MySQL 8 — alias as `row_count` instead.
    $rows = DB::select('
        SELECT table_name AS name,
               table_rows AS row_count,
               (data_length + index_length) AS bytes,
               ROUND((data_length + index_length) / 1024 / 1024, 2) AS mb
          FROM information_schema.tables
         WHERE table_schema = ?
         ORDER BY bytes DESC
    ', [$db]);

    if (empty($rows)) {
        $this->info('No tables.');

        return;
    }

    $total = 0;
    $this->table(
        ['Table', 'Rows', 'Size (MB)'],
        collect($rows)->map(function ($r) use (&$total) {
            $total += (int) $r->bytes;

            return [
                $r->name,
                number_format((int) $r->row_count),
                number_format((float) $r->mb, 2),
            ];
        })->all()
    );
    $this->info(sprintf(
        'Total: %s MB across %d tables.',
        number_format($total / 1024 / 1024, 2),
        count($rows)
    ));
})->purpose('Show database size + per-table breakdown');

/**
 * One-shot disk reclaim for the storage/framework/* growth that
 * accumulates on file-driver cache + sessions hosts. Equivalent to
 * the daily prune-file-cache + prune-file-sessions tasks but runs
 * RIGHT NOW with looser cutoffs and prints what it freed — useful
 * when prod is suddenly red-lining the disk quota and you can't
 * wait for the next scheduled run.
 *
 *   php artisan temhirt:reclaim-disk
 *   php artisan temhirt:reclaim-disk --dry-run
 *
 * Pairs with prune-file-cache for steady-state; this command is the
 * "I need bytes back today" button. Skips a full cache:clear since
 * that nukes live keys too — the mtime cutoff only takes stale ones.
 */
Artisan::command('temhirt:reclaim-disk {--dry-run : Report what would be freed without deleting}', function () {
    $dry = (bool) $this->option('dry-run');
    $cacheDir = storage_path('framework/cache/data');
    $sessionDir = storage_path('framework/sessions');
    $viewDir = storage_path('framework/views');

    // Match the daily-task cutoffs but tighter — this command is run
    // when disk is hot, so we sweep further back. File cache still
    // honours 7d (anything live is rewritten on read); sessions
    // honour session.lifetime so an in-flight visitor isn't kicked.
    $cacheCutoff = now()->subDays(7)->timestamp;
    $sessionCutoff = now()->subMinutes((int) config('session.lifetime') + 1440)->timestamp;

    $sweep = function (string $label, string $dir, int $cutoff, bool $recursive) use ($dry) {
        if (! is_dir($dir)) {
            $this->line("  {$label}: directory missing, skipped");

            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;
        $iter = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS))
            : new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);
        foreach ($iter as $f) {
            if (! $f->isFile()) {
                continue;
            }
            if (@filemtime($f->getPathname()) >= $cutoff) {
                continue;
            }
            $files++;
            $bytes += (int) @filesize($f->getPathname());
            if (! $dry) {
                @unlink($f->getPathname());
            }
        }
        $this->line(sprintf(
            '  %s: %s%d files, %s MB',
            str_pad($label, 12),
            $dry ? '[dry-run] would free ' : 'freed ',
            $files,
            number_format($bytes / 1024 / 1024, 2),
        ));

        return ['files' => $files, 'bytes' => $bytes];
    };

    $this->info($dry ? 'Reclaim disk (dry-run):' : 'Reclaim disk:');
    $a = $sweep('file-cache', $cacheDir, $cacheCutoff, true);
    $b = $sweep('sessions', $sessionDir, $sessionCutoff, false);
    // Compiled blades regenerate on next render — sweeping anything
    // older than 1 day is safe and removes views from deleted blades.
    $c = $sweep('views', $viewDir, now()->subDay()->timestamp, false);

    $totalFiles = $a['files'] + $b['files'] + $c['files'];
    $totalMb = ($a['bytes'] + $b['bytes'] + $c['bytes']) / 1024 / 1024;
    $this->info(sprintf(
        '%s%d files total, %s MB%s',
        $dry ? '[dry-run] ' : '',
        $totalFiles,
        number_format($totalMb, 2),
        $dry ? ' (no changes made)' : ' reclaimed.',
    ));
})->purpose('Reclaim disk by sweeping stale file-cache, sessions, and compiled views');

Artisan::command('school:reject {id} {--note=}', function (string $id) {
    $s = School::find($id);
    if (! $s) {
        $this->error("No school with id={$id}");

        return 1;
    }
    $note = $this->option('note');
    if (! $note) {
        $this->error('--note is required so we record why.');

        return 1;
    }
    $s->update([
        'kyc_status' => 'rejected',
        'kyc_verified_at' => null,
        'kyc_notes' => $note,
    ]);
    $this->warn("Rejected: {$s->name} — {$note}");
})->purpose('Mark a school as KYC-rejected (do not allow paid checkout)');

// admin:create previously had an inline definition here with positional
// name/phone args and hard-coded role=super_admin. It's been moved to
// app/Console/Commands/AdminCreate.php — option-based syntax, defaults
// to the new `sales` role, super-admin via --super.

/*
|--------------------------------------------------------------------------
| SEO — IndexNow ping
|--------------------------------------------------------------------------
| Push our public URL list to Bing/Yandex/Naver/Seznam via the IndexNow
| protocol. They poll the verification file at /{key}.txt to confirm
| host ownership, then crawl the submitted URLs within minutes.
|
| Usage:
|   php artisan seo:indexnow                       # all public URLs
|   php artisan seo:indexnow https://temhirt.com/am
|   php artisan seo:indexnow --dry                 # show payload, no POST
|
| Run after deploying landing-content updates. Daily auto-pings are
| pointless because the public URL list rarely changes.
*/
Artisan::command('seo:indexnow {urls?*} {--dry}', function () {
    $key = config('services.seo.indexnow_key');
    if (! $key) {
        $this->error('INDEXNOW_KEY is not set in .env — see .env.example.');

        return 1;
    }

    $base = config('app.url');
    $host = parse_url($base, PHP_URL_HOST);
    if (! $host) {
        $this->error("Couldn't derive host from APP_URL ({$base}).");

        return 1;
    }

    // Default to the canonical public URL list if none supplied.
    $urls = $this->argument('urls');
    if (empty($urls)) {
        $urls = array_map(
            fn ($row) => $row[0],
            LandingController::publicUrls(),
        );
    }

    $payload = [
        'host' => $host,
        'key' => $key,
        'keyLocation' => rtrim($base, '/')."/{$key}.txt",
        'urlList' => array_values($urls),
    ];

    if ($this->option('dry')) {
        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info('Dry run — nothing posted.');

        return 0;
    }

    $resp = Http::timeout(10)
        ->withHeaders(['Content-Type' => 'application/json; charset=utf-8'])
        ->post('https://api.indexnow.org/indexnow', $payload);

    // IndexNow returns 200 (accepted) or 202 (received, processing).
    // Anything else is a problem worth surfacing.
    if (in_array($resp->status(), [200, 202], true)) {
        $this->info("IndexNow {$resp->status()} — submitted ".count($urls)." URL(s) to {$host}.");

        return 0;
    }

    $this->error("IndexNow {$resp->status()}: ".$resp->body());

    return 1;
})->purpose('Ping IndexNow (Bing/Yandex/etc.) with the public URL list');

/*
|--------------------------------------------------------------------------
| SEO — pre-flight check
|--------------------------------------------------------------------------
| Everything the markup can't guarantee on its own. Canonical URLs,
| hreflang, og:url and the whole sitemap are built from APP_URL, so a
| production deploy carrying the dev default silently ships a sitemap full
| of localhost links — valid XML, zero indexable pages, and no error
| anywhere to notice it by.
|
|   php artisan seo:check
|
| Run it after any env change on the deploy host. Exits non-zero on a
| blocker so it can gate a release step.
*/
Artisan::command('seo:check', function () {
    $blockers = [];
    $warnings = [];

    // APP_URL — the root of every absolute URL we emit.
    $appUrl = (string) config('app.url');
    $host = parse_url($appUrl, PHP_URL_HOST);
    $scheme = parse_url($appUrl, PHP_URL_SCHEME);
    $isProd = app()->environment('production');

    if (! $host) {
        $blockers[] = "APP_URL has no host: {$appUrl}";
    } elseif (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        $msg = "APP_URL points at {$host} — canonical, hreflang, og:url and the sitemap would all be un-crawlable.";
        $isProd ? $blockers[] = $msg : $warnings[] = $msg.' (fine locally.)';
    } elseif ($scheme !== 'https') {
        $blockers[] = "APP_URL is {$scheme}://, not https:// — Google treats the http variant as a separate, weaker property.";
    }

    // og:image — a 404 here breaks every share preview on Telegram,
    // WhatsApp, Facebook and X, which is where most of our traffic is
    // actually shared. Silent failure: the tag renders fine either way.
    $ogImage = public_path('og-image.png');
    if (! is_file($ogImage)) {
        $blockers[] = 'public/og-image.png is missing — og:image and twitter:image both 404.';
    }

    // Instant indexing. Search Console verification isn't checked here —
    // it's a DNS TXT record on the domain, invisible to the app.
    if (! config('services.seo.indexnow_key')) {
        $warnings[] = 'INDEXNOW_KEY is unset — /{key}.txt route is not registered, so seo:indexnow cannot submit.';
    }

    foreach ($blockers as $line) {
        $this->error('  ✗ '.$line);
    }
    foreach ($warnings as $line) {
        $this->warn('  ! '.$line);
    }

    if (! $blockers && ! $warnings) {
        $this->info("SEO pre-flight clean — serving {$appUrl}.");

        return 0;
    }

    $this->newLine();
    $this->line(sprintf('%d blocker(s), %d warning(s).', count($blockers), count($warnings)));

    return $blockers ? 1 : 0;
})->purpose('Verify the env-dependent SEO surface (APP_URL, og:image, IndexNow key)');

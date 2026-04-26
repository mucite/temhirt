<?php

use App\Models\Announcement;
use App\Models\Invite;
use App\Models\PasswordResetToken;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\SmsService;
use App\Support\TenantContext;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled cleanup
|--------------------------------------------------------------------------
| Auth-adjacent tables grow forever if we don't prune. Each task is small,
| safe, and idempotent. Run on the host with `php artisan schedule:work`
| or via cron `* * * * * php artisan schedule:run`.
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

// Stale announcement drafts — anything still in 'draft' status after 24h
// was abandoned. Pruning keeps the table clean so the index/dedupe
// queries don't drag a year of orphans.
Schedule::call(function () {
    \App\Support\TenantContext::runWithout(function () {
        Announcement::where('status', 'draft')
            ->where('created_at', '<', now()->subDay())
            ->delete();
    });
})->daily()->name('prune-stale-drafts')->onOneServer();

// SMS retention. Privacy policy commits to 12 months — anything older
// is liability without value (the school can't act on a 2-year-old SMS,
// and parents can request deletion under Proclamation 1321/2024).
//
// This is the BIG storage win: at ~1,900 SMS/school/month, 12 months of
// retention caps a 10-school deployment at ~228,000 rows ≈ ~80MB. Without
// pruning, the table grows linearly forever. Configurable via
// SMS_RETENTION_DAYS in .env (default 365) for schools that need a
// shorter window.
Schedule::call(function () {
    \App\Support\TenantContext::runWithout(function () {
        $days = (int) env('SMS_RETENTION_DAYS', 365);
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
|
| Run by `php artisan schedule:work` on the host (or via cron 1-min tick).
*/
Schedule::call(function () {
    TenantContext::runWithout(function () {
        \Illuminate\Support\Facades\Log::info('[BILLING REMINDERS] start');

        // 1) Paid plans expiring in ~24-36h → "ends tomorrow" SMS.
        // The window is 24h wide so a daily run picks up each plan once.
        $expSoonStart = now()->addHours(12);
        $expSoonEnd   = now()->addHours(36);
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
        $graceEnd   = now();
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
        if (! $principal || (! $principal->phone && ! $school->phone)) return;

        // Idempotency: don't double-send if today's run hit a row that
        // yesterday's run already covered (window edges overlap by an hour).
        $alreadySent = SmsMessage::where('school_id', $school->id)
            ->where('related_id', $school->id)
            ->where('body', 'like', '%'.mb_substr($school->name, 0, 40).'%')
            ->where('type', 'custom')
            ->where('created_at', '>=', now()->subHours(23))
            ->exists();
        if ($alreadySent) return;

        $sms = app(SmsService::class);
        $sms->send(
            $school->id,
            $principal->name,
            $principal->phone ?? $school->phone,
            $template,
            [
                'name'       => explode(' ', $principal->name)[0] ?? $principal->name,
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
        $n = app(\App\Services\ChapaService::class)->cancelStalePendings();
        if ($n > 0) {
            \Illuminate\Support\Facades\Log::info('[CHAPA] cancelled stale pendings', ['count' => $n]);
        }
    });
})->hourly()->name('cancel-stale-checkouts')->onOneServer();

// ── TEMPORARY heartbeat — REMOVE after verifying Plesk cron ──────────
// Writes the current ISO timestamp to storage/logs/heartbeat.txt every
// minute. Open that file in Plesk File Manager; if its timestamp is
// within the last minute, the host's `* * * * * php artisan schedule:run`
// is firing. Once confirmed, delete this block — there's no point burning
// a write per minute forever.
Schedule::call(function () {
    @file_put_contents(
        storage_path('logs/heartbeat.txt'),
        now()->toIso8601String()."\n",
    );
})->everyMinute()->name('heartbeat')->onOneServer();

// Drain the queue every minute. We can't run a daemon `queue:work` on
// the Plesk shared host (no shell, no supervisor), so we lean on the
// same `schedule:run` cron that's already firing every minute. The job
// runs until the queue is empty or the time cap hits, then exits — the
// next minute's tick picks up where it left off.
//
// --max-time guards against a runaway worker stretching past the next
// tick (Laravel's default schedule lock is 1 minute on `onOneServer`).
// --tries=3 + backoff matches the BroadcastAnnouncementSms expectation.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3 --backoff=10')
    ->everyMinute()
    ->name('drain-queue')
    ->withoutOverlapping(60)
    ->onOneServer();

// Failed jobs older than 30 days — Laravel's built-in command.
Schedule::command('queue:prune-failed --hours=720')
    ->daily()
    ->name('prune-failed-jobs')
    ->onOneServer();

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
    if ($rows->isEmpty()) { $this->info('No pending schools.'); return; }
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

Artisan::command('school:verify {id} {--note=}', function (string $id) {
    $s = School::find($id);
    if (! $s) { $this->error("No school with id={$id}"); return 1; }
    $s->update([
        'kyc_status'      => 'verified',
        'kyc_verified_at' => now(),
        'kyc_notes'       => $this->option('note'),
    ]);
    $this->info("Verified: {$s->name}");
})->purpose('Mark a school as KYC-verified — unlocks Chapa checkout');

/**
 * Storage visibility — `php artisan db:size` shows total DB size + each
 * table's row count and on-disk size. Useful to spot runaway growth
 * before it becomes a host-quota problem.
 *
 * Reads MySQL's information_schema; works on MySQL 8 + MariaDB 10.6+.
 */
Artisan::command('db:size', function () {
    $db = \Illuminate\Support\Facades\DB::connection()->getDatabaseName();
    // `rows` is a reserved word in MySQL 8 — alias as `row_count` instead.
    $rows = \Illuminate\Support\Facades\DB::select("
        SELECT table_name AS name,
               table_rows AS row_count,
               (data_length + index_length) AS bytes,
               ROUND((data_length + index_length) / 1024 / 1024, 2) AS mb
          FROM information_schema.tables
         WHERE table_schema = ?
         ORDER BY bytes DESC
    ", [$db]);

    if (empty($rows)) { $this->info('No tables.'); return; }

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

Artisan::command('school:reject {id} {--note=}', function (string $id) {
    $s = School::find($id);
    if (! $s) { $this->error("No school with id={$id}"); return 1; }
    $note = $this->option('note');
    if (! $note) { $this->error('--note is required so we record why.'); return 1; }
    $s->update([
        'kyc_status'      => 'rejected',
        'kyc_verified_at' => null,
        'kyc_notes'       => $note,
    ]);
    $this->warn("Rejected: {$s->name} — {$note}");
})->purpose('Mark a school as KYC-rejected (do not allow paid checkout)');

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
|   php artisan seo:indexnow https://temhirt.com/en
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
            \App\Http\Controllers\LandingController::publicUrls(),
        );
    }

    $payload = [
        'host'        => $host,
        'key'         => $key,
        'keyLocation' => rtrim($base, '/')."/{$key}.txt",
        'urlList'     => array_values($urls),
    ];

    if ($this->option('dry')) {
        $this->line(json_encode($payload, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
        $this->info('Dry run — nothing posted.');
        return 0;
    }

    $resp = \Illuminate\Support\Facades\Http::timeout(10)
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

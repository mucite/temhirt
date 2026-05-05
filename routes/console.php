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
use App\Support\EthiopianPhone;
use App\Support\TenantContext;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| admin:create — provision an admin-panel user (super-admin or sales)
|--------------------------------------------------------------------------
| Creates a User row attached to the internal `platform-admin` school
| with the chosen role. TOTP enrollment is forced on first login by the
| admin middleware, so the password set here is only valid until the
| user lands on /admin/security and finishes setup.
|
|   php artisan admin:create info@easymaz.com 'name=Selam Oman' 'phone=0911000222' role=sales
|
| Idempotent on email: re-running with an existing email refuses
| rather than silently overwriting (avoids accidental password resets).
| Defaults to role=sales since super-admin should be a deliberate
| `--super` opt-in rather than a typo away.
*/
Artisan::command(
    'admin:create {email} {--name= : Display name (used in 2FA setup + SMS greetings)} {--phone= : Login phone, Ethiopian format} {--password= : Initial password (>= 12 chars). Random if omitted.} {--super : Create a super-admin instead of sales}',
    function () {
        $email = strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Email '{$email}' isn't valid.");

            return 1;
        }

        if (User::where('email', $email)->exists()) {
            $this->error("A user with email {$email} already exists. Refusing to overwrite.");

            return 1;
        }

        $role = $this->option('super') ? 'super_admin' : 'sales';
        $name = trim((string) $this->option('name')) ?: ($role === 'super_admin' ? 'Platform Admin' : 'Sales');
        $phoneRaw = trim((string) $this->option('phone'));
        $phone = $phoneRaw !== '' ? EthiopianPhone::normalize($phoneRaw) : null;
        if ($phoneRaw !== '' && $phone === null) {
            $this->error("Phone '{$phoneRaw}' doesn't look like a valid Ethiopian number.");

            return 1;
        }

        $password = (string) $this->option('password');
        $generated = $password === '';
        if ($generated) {
            $password = Str::password(16, true, true, false);
        }
        if (strlen($password) < 12) {
            $this->error('Password must be at least 12 characters.');

            return 1;
        }

        // Make sure the platform-admin school exists — required because
        // every User row has a school_id FK. PlatformAdminSeeder creates
        // it; if it's missing (fresh dev DB), bail with a clear hint.
        if (! School::find('platform-admin')) {
            $this->error('platform-admin school row missing. Run `php artisan db:seed --class=PlatformAdminSeeder` first.');

            return 1;
        }

        User::create([
            'id' => (string) Str::uuid(),
            'school_id' => 'platform-admin',
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password_hash' => Hash::make($password),
            'role' => $role,
            'phone_verified_at' => $phone ? now() : null,
            'email_verified_at' => now(),
            'created_at' => now(),
        ]);

        $this->info("Created {$role} user: {$email}");
        $this->line("Name:  {$name}");
        if ($phone) {
            $this->line("Phone: {$phone}");
        }
        if ($generated) {
            $this->warn('Generated password (share once, then have them rotate it):');
            $this->line("  {$password}");
        } else {
            $this->line('Password: (set from --password option)');
        }
        $this->line('First login: must enroll in 2FA at /admin/security before any other admin page is reachable.');

        return 0;
    }
)->purpose('Create a super-admin or sales user for the /admin panel');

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
    TenantContext::runWithout(function () {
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
    TenantContext::runWithout(function () {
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

        $sms = app(SmsService::class);
        $sms->send(
            $school->id,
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

// Drain the queue every minute. Runs IN-PROCESS via Artisan::call —
// not Schedule::command — because the host (Plesk shared, no shell)
// can't fork a child PHP process via Symfony\Process, which is what
// Schedule::command would try to do (exit code 255). Artisan::call
// stays inside the current PHP process, so no proc_open is needed.
//
// We hit the same one-tick budget cron-job.org gives us via the public
// /internal/cron-tick route, so --max-time stays comfortably under
// PHP-FPM's default 30s execution cap with headroom.
Schedule::call(function () {
    Artisan::call('queue:work', [
        '--stop-when-empty' => true,
        '--max-time' => 20,
        '--tries' => 3,
        '--backoff' => 10,
    ]);
})->everyMinute()->name('drain-queue')->withoutOverlapping(60)->onOneServer();

// Deliver SMS rows that were deferred by the after-hours quiet gate.
// SmsService::send() writes status='scheduled' + scheduled_for=next 06:00
// when an after-hours weekday/Saturday submit can't fire immediately.
// This sweep walks due rows during the send window and pushes them to
// the gateway. Atomic batch claim (status: scheduled → pending) makes
// double-tick races safe. Tenant scope is bypassed inside SmsService so
// one platform-side run can drain every school's backlog.
Schedule::call(function () {
    app(SmsService::class)->deliverDue();
})
    ->everyFiveMinutes()
    ->between('06:00', '21:00')->timezone('Africa/Addis_Ababa')
    ->name('deliver-scheduled-sms')
    ->withoutOverlapping(10)
    ->onOneServer();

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

// Failed jobs older than 30 days. Same in-process pattern — calling
// Schedule::command here would also try to fork and fail on this host.
Schedule::call(function () {
    Artisan::call('queue:prune-failed', [
        '--hours' => 720,
    ]);
})->daily()->name('prune-failed-jobs')->onOneServer();

// File-cache sweeper. CACHE_STORE=file writes one file per cache key
// in storage/framework/cache/data/<aa>/<bb>/<hash>. Laravel only
// deletes a file on read-after-expiry — keys that are never re-read
// (one-shot rate-limit buckets, dead throttle keys, abandoned
// memoizations) sit on disk forever. On a busy host this is the
// dominant disk-growth source, easily into the hundreds of MB.
//
// We can't cheaply parse each file's embedded TTL, so we sweep by
// mtime: anything not touched in 7 days is fair game. A live cache
// entry would be rewritten (mtime updated) on every read or refresh,
// so this only catches truly stale keys.
//
// Recursive walk because Laravel buckets keys two levels deep
// (data/<aa>/<bb>/<hash>) so a flat glob() misses everything.
Schedule::call(function () {
    $dir = storage_path('framework/cache/data');
    if (! is_dir($dir)) {
        return;
    }
    $cutoff = now()->subDays(7)->timestamp;
    $rii = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($rii as $f) {
        if ($f->isFile() && @filemtime($f->getPathname()) < $cutoff) {
            @unlink($f->getPathname());
        }
    }
})->daily()->name('prune-file-cache')->onOneServer();

// File-session sweeper. SESSION_DRIVER=file means one file per visitor
// in storage/framework/sessions/. Laravel's built-in GC fires
// probabilistically per request — on a low-traffic shared host the
// dice rarely roll for it, so files pile up forever. We sweep nightly
// at session.lifetime + 1 day to be safe against clock skew.
Schedule::call(function () {
    $dir = storage_path('framework/sessions');
    if (! is_dir($dir)) {
        return;
    }
    $cutoff = now()->subMinutes((int) config('session.lifetime') + 1440)->timestamp;
    foreach (glob($dir.'/*') as $f) {
        if (is_file($f) && @filemtime($f) < $cutoff) {
            @unlink($f);
        }
    }
})->daily()->name('prune-file-sessions')->onOneServer();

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

Artisan::command('school:verify {id} {--note=}', function (string $id) {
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
})->purpose('Mark a school as KYC-verified — unlocks Chapa checkout');

/**
 * Storage visibility — `php artisan db:size` shows total DB size + each
 * table's row count and on-disk size. Useful to spot runaway growth
 * before it becomes a host-quota problem.
 *
 * Reads MySQL's information_schema; works on MySQL 8 + MariaDB 10.6+.
 */
Artisan::command('db:size', function () {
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

/*
|--------------------------------------------------------------------------
| admin:create — provision a new platform super-admin
|--------------------------------------------------------------------------
| Replaces the tinker recipe for adding a support / BD hire to the
| platform-admin school. Idempotent at the email level (refuses if the
| email already exists; never silently overwrites a password). Phone is
| normalized through the same helper the signup form uses, so a value
| like "0911 555 444" is fine.
|
| Usage:
|   php artisan admin:create helen@easymaz.et "Helen / BD" 0911555444
|   php artisan admin:create ops@easymaz.et "Ops Team" 0911555444 --password=initial-temp
|
| If --password is omitted a 16-char random temp password is generated
| and printed once at the end. The new admin is required to set up TOTP
| at /admin/security on first login (the SuperAdmin middleware refuses
| every other route until 2FA is enrolled).
*/
Artisan::command('admin:create {email} {name} {phone} {--password=}', function (string $email, string $name, string $phone) {
    $email = strtolower(trim($email));
    $name = trim($name);

    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error("Invalid email format: {$email}");

        return 1;
    }
    if (mb_strlen($name) < 2) {
        $this->error('Name must be at least 2 characters.');

        return 1;
    }

    $normalizedPhone = EthiopianPhone::normalize($phone);
    if ($normalizedPhone === null) {
        $this->error("Phone doesn't look like a valid Ethiopian number: {$phone}");

        return 1;
    }

    if (User::where('email', $email)->exists()) {
        // Refuse rather than promote-in-place. Promoting a regular user
        // to super_admin would also need to move their school_id, which
        // strands their existing tenant data — see the docs on Q1 vs Q2.
        $this->error("A user with email {$email} already exists. Refusing — create a NEW admin under a different email instead.");

        return 1;
    }

    if (! School::where('id', 'platform-admin')->exists()) {
        // Should never happen on a properly-seeded host (PlatformAdminSeeder
        // creates the row) but worth a clear error rather than a silent
        // FK violation.
        $this->error("The 'platform-admin' school row is missing. Run `php artisan db:seed --class=PlatformAdminSeeder` first.");

        return 1;
    }

    $password = $this->option('password') ?: Str::password(16, symbols: false);
    $generated = ! $this->option('password');

    $user = User::create([
        'id' => (string) Str::uuid(),
        'school_id' => 'platform-admin',
        'name' => $name,
        'email' => $email,
        'phone' => $normalizedPhone,
        'password_hash' => Hash::make($password),
        'role' => 'super_admin',
        'phone_verified_at' => now(),
        'email_verified_at' => now(),
    ]);

    $this->info("✓ Super admin created: {$user->email}  (id={$user->id})");
    if ($generated) {
        $this->newLine();
        $this->warn("Temporary password (share securely, not over SMS): {$password}");
        $this->newLine();
    }
    $this->line('Next steps for the new admin:');
    $this->line('  1. Sign in at /login');
    $this->line('  2. Set up TOTP at /admin/security  (super_admin middleware refuses everything else without 2FA)');
    $this->line('  3. Rotate the password at /settings/account');
})->purpose('Provision a new platform super-admin under platform-admin school');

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
|   php artisan seo:indexnow https://temhirt.et/en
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

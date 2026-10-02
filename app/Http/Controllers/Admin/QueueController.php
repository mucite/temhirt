<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SmsMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Real-time queue monitor. The host (Plesk shared, no shell) can't run
 * Horizon (no Redis) or Pulse cleanly (no long-running daemon — see the
 * drain-queue note in routes/console.php). This page is the lightweight
 * substitute: a server-rendered view of `jobs`, `failed_jobs`, and SMS
 * delivery state, auto-refreshed via meta refresh so a stuck queue or
 * a rising failure count is visible without leaving the dashboard.
 *
 * Retry/forget are wired through Artisan::call (in-process) for the
 * same reason the queue worker is — Symfony\Process can't fork on this
 * host.
 */
class QueueController extends Controller
{
    public function index(Request $request)
    {
        // ── jobs (pending) ────────────────────────────────
        // Counts per queue + the oldest waiting row's age, so a stuck
        // queue jumps out even if the count is small.
        $now = time();
        $perQueue = DB::table('jobs')
            ->selectRaw('queue,
                         COUNT(*) AS pending,
                         SUM(CASE WHEN reserved_at IS NOT NULL THEN 1 ELSE 0 END) AS reserved,
                         MIN(available_at) AS oldest_available')
            ->groupBy('queue')
            ->orderByDesc('pending')
            ->get()
            ->map(function ($r) use ($now) {
                $waitSec = $r->oldest_available ? max(0, $now - (int) $r->oldest_available) : null;

                return [
                    'queue' => $r->queue,
                    'pending' => (int) $r->pending,
                    'reserved' => (int) $r->reserved,
                    'oldestWaitSec' => $waitSec,
                ];
            });

        $totalPending = (int) DB::table('jobs')->count();
        $totalReserved = (int) DB::table('jobs')->whereNotNull('reserved_at')->count();

        // ── failed_jobs ──────────────────────────────────
        $failedTotal = (int) DB::table('failed_jobs')->count();
        $failedRecent = DB::table('failed_jobs')
            ->orderByDesc('failed_at')
            ->limit(25)
            ->get(['uuid', 'queue', 'payload', 'exception', 'failed_at'])
            ->map(function ($r) {
                $payload = json_decode($r->payload, true);
                $jobClass = $payload['displayName'] ?? ($payload['data']['commandName'] ?? 'unknown');

                // First non-trace line of the exception is the useful summary.
                $excerpt = explode("\n", trim((string) $r->exception))[0];

                return [
                    'uuid' => $r->uuid,
                    'queue' => $r->queue,
                    'job' => $jobClass,
                    'excerpt' => mb_strimwidth($excerpt, 0, 220, '…'),
                    'failedAt' => $r->failed_at,
                ];
            });

        // ── SMS pipeline ─────────────────────────────────
        // The queue numbers above only cover Laravel jobs. The SMS layer
        // has its own state machine in `sms_messages` (scheduled rows
        // waiting for the 06:00 window, pending rows on the gateway,
        // etc.) — surface that next to the job counts so a "queue is
        // empty but no SMS going out" situation is obvious.
        $smsCounts = SmsMessage::selectRaw('status, COUNT(*) AS c')
            ->whereIn('status', ['pending', 'scheduled', 'failed'])
            ->groupBy('status')
            ->pluck('c', 'status');

        $smsRecentFailed = SmsMessage::where('status', 'failed')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get(['id', 'recipient_phone', 'type', 'error_message', 'provider_error', 'created_at']);

        return view('admin.queue', compact(
            'perQueue', 'totalPending', 'totalReserved',
            'failedTotal', 'failedRecent',
            'smsCounts', 'smsRecentFailed',
        ));
    }

    /**
     * Retry a failed job (or all of them when uuid is omitted). Runs
     * in-process via Artisan::call — Symfony\Process can't fork on
     * this host. Same pattern as drain-queue in routes/console.php.
     */
    public function retry(Request $request)
    {
        $uuid = $request->input('uuid');

        Artisan::call('queue:retry', [
            'id' => [$uuid ?: 'all'],
        ]);

        return back()->with('toast', __('admin.queue.toast.retried'));
    }

    /**
     * Permanently forget a single failed job.
     */
    public function forget(Request $request)
    {
        $uuid = (string) $request->input('uuid', '');
        if ($uuid === '') {
            return back();
        }

        Artisan::call('queue:forget', ['id' => $uuid]);

        return back()->with('toast', __('admin.queue.toast.forgot'));
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Laravel Cloud's scheduler runs `schedule:run` every minute, and a task
 * that throws only shows up in a log nobody reads. This pins the schedule
 * down: every expected task is registered, the Plesk-era leftovers are
 * gone, and every task runs cleanly against an empty database.
 */
class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED = [
        'prune-expired-sessions',
        'prune-stale-invites',
        'prune-reset-tokens',
        'prune-stale-drafts',
        'prune-old-sms',
        'billing-reminders',
        'cancel-stale-checkouts',
        'deliver-scheduled-sms',
        'roll-over-undelivered-sms',
        'prune-failed-jobs',
        'prune-expired-cache',
        'fail-stuck-pending-sms',
    ];

    private function events(): \Illuminate\Support\Collection
    {
        return collect(app(Schedule::class)->events())->keyBy->description;
    }

    public function test_every_expected_task_is_registered_on_one_server(): void
    {
        $events = $this->events();

        $this->assertEqualsCanonicalizing(self::EXPECTED, $events->keys()->all());
        foreach ($events as $name => $event) {
            $this->assertTrue($event->onOneServer, "{$name} must run on one server");
        }
    }

    public function test_every_callback_task_runs_without_throwing(): void
    {
        $this->events()
            ->filter(fn ($event) => $event instanceof CallbackEvent)
            ->each(fn ($event) => $event->run($this->app));

        $this->addToAssertionCount(1);
    }

    public function test_failed_job_pruning_command_succeeds(): void
    {
        // prune-failed-jobs is a command event; running it through the
        // event would spawn a subprocess outside the test database.
        $this->artisan('queue:prune-failed', ['--hours' => 720])->assertSuccessful();
    }

    public function test_prune_expired_cache_deletes_only_expired_rows(): void
    {
        config(['cache.default' => 'database']);
        DB::table('cache')->insert([
            ['key' => 'stale', 'value' => 's:1:"x";', 'expiration' => time() - 60],
            ['key' => 'live', 'value' => 's:1:"x";', 'expiration' => time() + 3600],
        ]);
        DB::table('cache_locks')->insert([
            ['key' => 'stale-lock', 'owner' => 'a', 'expiration' => time() - 60],
            ['key' => 'live-lock', 'owner' => 'b', 'expiration' => time() + 3600],
        ]);

        $this->events()['prune-expired-cache']->run($this->app);

        $this->assertSame(['live'], DB::table('cache')->pluck('key')->all());
        $this->assertSame(['live-lock'], DB::table('cache_locks')->pluck('key')->all());
    }

    public function test_external_cron_tick_route_is_gone(): void
    {
        // Cloud runs the scheduler itself; the token-guarded HTTP pinger
        // from the Plesk era must not come back.
        $this->get('/internal/cron-tick?token=anything')->assertNotFound();
    }
}

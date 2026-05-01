<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Coverage for the file-cache sweeper that replaced the dead DB-cache
 * pruner. The original prune-expired-cache task queried `cache` /
 * `cache_locks` tables that were dropped in migration 2026_04_29_020000;
 * the new sweep walks storage/framework/cache/data recursively and
 * unlinks files older than 7 days, since Laravel's file driver never
 * cleans up keys that are never re-read after expiry.
 */
class PruneFileCacheTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheDir = storage_path('framework/cache/data');
        if (! is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0755, true);
        }
    }

    public function test_task_is_registered_under_expected_name(): void
    {
        $names = collect(app(Schedule::class)->events())
            ->map(fn ($e) => $e->description)
            ->all();

        $this->assertContains('prune-file-cache', $names);
        $this->assertNotContains('prune-expired-cache', $names,
            'the dead DB-cache pruner must be gone — it queried tables that were dropped');
    }

    public function test_sweep_unlinks_stale_files_and_keeps_recent_ones(): void
    {
        // Seed two files in Laravel's two-level bucket layout.
        $stalePath = $this->cacheDir.'/aa/bb/stalehash';
        $freshPath = $this->cacheDir.'/cc/dd/freshhash';
        @mkdir(dirname($stalePath), 0755, true);
        @mkdir(dirname($freshPath), 0755, true);
        file_put_contents($stalePath, 'stale-content');
        file_put_contents($freshPath, 'fresh-content');

        // Backdate the stale file 30 days; leave the fresh one untouched.
        touch($stalePath, Carbon::now()->subDays(30)->timestamp);
        touch($freshPath, Carbon::now()->timestamp);

        // Find and run the closure that backs the schedule entry.
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => $e->description === 'prune-file-cache');
        $this->assertNotNull($event, 'prune-file-cache must be registered');
        $event->run($this->app);

        $this->assertFileDoesNotExist($stalePath, 'a 30-day-old file must be swept');
        $this->assertFileExists($freshPath, 'a freshly-touched file must survive');

        // Cleanup so subsequent tests get a clean cache dir.
        @unlink($freshPath);
        @rmdir(dirname($freshPath));
        @rmdir(dirname(dirname($freshPath)));
        @rmdir(dirname($stalePath));
        @rmdir(dirname(dirname($stalePath)));
    }

    public function test_sweep_no_ops_when_cache_dir_missing(): void
    {
        // Move the data dir aside — the sweeper must not throw. The
        // assertion is implicit: any uncaught exception fails the test.
        $this->expectNotToPerformAssertions();

        $shadow = $this->cacheDir.'.shadow';
        if (is_dir($this->cacheDir)) {
            rename($this->cacheDir, $shadow);
        }

        try {
            $event = collect(app(Schedule::class)->events())
                ->first(fn ($e) => $e->description === 'prune-file-cache');
            $event->run($this->app);
        } finally {
            if (is_dir($shadow)) {
                rename($shadow, $this->cacheDir);
            }
        }
    }
}

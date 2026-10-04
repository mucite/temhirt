<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Expired cache rows and locks are swept daily; live ones are left alone.
 */
class PruneExpiredCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_expired_cache_rows_and_locks_are_deleted(): void
    {
        config(['cache.default' => 'database']);
        $past = time() - 60;
        $future = time() + 600;
        DB::table('cache')->insert([
            ['key' => 'old-code', 'value' => 'x', 'expiration' => $past],
            ['key' => 'live-code', 'value' => 'x', 'expiration' => $future],
        ]);
        DB::table('cache_locks')->insert([
            ['key' => 'old-lock', 'owner' => 'a', 'expiration' => $past],
            ['key' => 'live-lock', 'owner' => 'b', 'expiration' => $future],
        ]);

        $this->artisan('cache:prune-expired')
            ->expectsOutput('Deleted 1 expired cache row(s) and 1 expired lock(s).')
            ->assertSuccessful();

        $this->assertSame(['live-code'], DB::table('cache')->pluck('key')->all());
        $this->assertSame(['live-lock'], DB::table('cache_locks')->pluck('key')->all());
    }

    public function test_it_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'cache:prune-expired'));

        $this->assertNotNull($event, 'cache:prune-expired is on the schedule');
        $this->assertSame('0 0 * * *', $event->expression);
    }
}

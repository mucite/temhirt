<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes expired rows from the database cache and its lock table.
 *
 * Laravel's database cache never sweeps on its own: an expired row is removed only when that same key
 * is read again, so codes, counters and one-off keys that are never looked up a second time stay
 * forever. Locks are swept at random on a small share of acquisitions, which keeps them bounded but
 * not tidy. Only expired rows go — live ones are a principal's verification code, rate-limit counts
 * and the locks that stop a scheduled task or a grade save running twice.
 *
 * Scheduled daily in routes/console.php. A no-op unless the cache store is `database`.
 */
class PruneExpiredCache extends Command
{
    protected $signature = 'cache:prune-expired';

    protected $description = 'Delete expired rows from the database cache and cache_locks tables';

    public function handle(): int
    {
        $store = config('cache.default');
        if (config("cache.stores.{$store}.driver") !== 'database') {
            $this->info("Cache store '{$store}' is not the database; nothing to prune.");

            return self::SUCCESS;
        }

        $connection = DB::connection(config("cache.stores.{$store}.connection"));
        $now = time();
        // `?:` rather than a config default: the keys exist in Laravel's config with null values
        // (lock_table is null unless DB_CACHE_LOCK_TABLE is set), which a default argument does not catch.
        $cache = $connection->table(config("cache.stores.{$store}.table") ?: 'cache')
            ->where('expiration', '<', $now)->delete();
        $locks = DB::connection(config("cache.stores.{$store}.lock_connection") ?: config("cache.stores.{$store}.connection"))
            ->table(config("cache.stores.{$store}.lock_table") ?: 'cache_locks')
            ->where('expiration', '<', $now)->delete();

        $this->info("Deleted {$cache} expired cache row(s) and {$locks} expired lock(s).");

        return self::SUCCESS;
    }
}

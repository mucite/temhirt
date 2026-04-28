<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Drop the `cache` and `cache_locks` tables.
 *
 * The app now defaults to `CACHE_STORE=file` — see `.env.example`. The
 * old `database` cache driver needed these tables; we no longer do.
 * Production deploys that ran the original create-cache-table migration
 * have the tables sitting unused; this migration removes them.
 *
 * Safe across deployment states:
 *   - Fresh install: the create-cache-table migration was deleted from
 *     the codebase, so the tables never existed. `dropIfExists` no-ops.
 *   - Existing prod: tables exist as historical baggage. Dropped here.
 *
 * IMPORTANT: this migration must run AFTER the operator switches to
 * `CACHE_STORE=file` in .env. If you still have `CACHE_STORE=database`
 * when this runs, the next request that touches the cache will throw
 * "Table 'cache' doesn't exist". The deploy order is:
 *
 *   1. Pull the new code
 *   2. Set CACHE_STORE=file in .env (and config:clear)
 *   3. Run migrations (this one drops the tables)
 *
 * Reversible: `down()` re-creates the tables with the same shape they
 * originally had, so a rollback works cleanly if you need to flip
 * back to `CACHE_STORE=database`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('cache_locks');
        Schema::dropIfExists('cache');
    }

    public function down(): void
    {
        Schema::create('cache', function ($t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->bigInteger('expiration')->index();
        });

        Schema::create('cache_locks', function ($t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->bigInteger('expiration')->index();
        });
    }
};

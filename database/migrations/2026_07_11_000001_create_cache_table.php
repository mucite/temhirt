<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cache + cache-lock tables for the `database` cache store.
 *
 * On Laravel Cloud the app runs across multiple ephemeral instances, so
 * the `file` cache store is unsafe: keys written on one instance are
 * invisible to another (and the whole store is wiped on every deploy).
 * That breaks the billing-reminder idempotency guard in
 * routes/console.php (Cache::has) — a school could get the same reminder
 * SMS twice — and the `->onOneServer()` scheduler locks. The database
 * store gives every instance one shared, atomic view.
 *
 * `cache_locks` backs atomic locks (Cache::lock / ->onOneServer()).
 *
 * Redis is the eventual upgrade for cache; until then this keeps prod
 * correct with no extra infra beyond the MySQL we already have.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });

        Schema::create('cache_locks', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cache');
        Schema::dropIfExists('cache_locks');
    }
};

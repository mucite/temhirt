<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Store invite tokens hashed instead of in the clear.
 *
 * `invites.id` was the raw token from the join link, stored verbatim.
 * That made the table a set of live credentials: anyone who could read it
 * — a database backup, a support query, a read-only replica, an operator
 * glancing at rows — could accept any pending invite and become a teacher
 * at that school, with that school's roster and SMS quota behind them.
 *
 * Hashing at rest fixes the leak without changing the links already in
 * people's hands. Lookup hashes the incoming token and matches on that,
 * so the plaintext only ever exists in the URL the principal shares. Same
 * shape Laravel uses for password-reset tokens.
 *
 * SHA-256 rather than a password hash on purpose: the token carries ~285
 * bits of entropy from Str::random(48), so there is nothing to brute
 * force and a slow KDF would only add latency to every join request.
 *
 * Rewriting the primary key is safe — nothing references invites.id.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Only pending rows matter; accepted and cancelled tokens are dead
        // already, but hash them anyway so the column has one format and a
        // future reader can't mistake a leftover for a usable token.
        DB::table('invites')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                // 64 hex chars, well inside the existing string(128).
                DB::table('invites')
                    ->where('id', $row->id)
                    ->update(['id' => hash('sha256', $row->id)]);
            }
        });
    }

    public function down(): void
    {
        // Irreversible by design: the plaintext tokens are gone, which is
        // the entire point. Outstanding invites have to be re-issued.
    }
};

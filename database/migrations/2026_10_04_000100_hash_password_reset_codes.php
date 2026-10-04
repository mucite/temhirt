<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reset codes are stored hashed, as invite tokens already are: the code goes out by SMS and the row
 * keeps only sha256(code), so a database read, a backup or a log is not a live code.
 *
 * Existing rows are hashed in place. The longest-lived is thirty minutes old, so this is about not
 * leaving a plaintext column behind rather than about any code still being usable.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Read every id first, then rewrite. Paging by id while rewriting id (chunkById) can meet a
        // freshly written hash again further along and hash it twice. The table holds at most a few
        // hours of requests, so reading it whole is fine.
        $ids = DB::table('password_reset_tokens')->pluck('id');
        foreach ($ids as $id) {
            // 64 hex characters, inside the existing string(128).
            DB::table('password_reset_tokens')
                ->where('id', $id)
                ->update(['id' => hash('sha256', strtoupper(trim($id)))]);
        }
    }

    public function down(): void
    {
        // Irreversible by design: the plaintext codes are gone, which is the point. A user mid-reset
        // asks for a new code.
    }
};

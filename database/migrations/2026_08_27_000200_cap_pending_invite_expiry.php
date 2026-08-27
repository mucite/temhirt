<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bring invites issued under the old 14-day window down to the current one.
 *
 * Shortening auth.invite_expiry_hours only affects links issued after the
 * deploy. Everything already in circulation kept its fortnight, which is
 * the exposure the change existed to close — and those are precisely the
 * links that have been sitting in inboxes and chat threads long enough to
 * have been forwarded.
 *
 * Caps rather than truncates: an invite that already expires sooner than
 * the window keeps its own date, so this can only ever shorten a link's
 * life, never extend one. Accepted and cancelled rows are left alone —
 * they are dead regardless of what the column says.
 *
 * A teacher mid-signup can lose a link they were about to use. That is the
 * intended trade: re-issuing is one click for the principal, and the
 * alternative is leaving known-stale credentials live.
 */
return new class extends Migration
{
    public function up(): void
    {
        $cutoff = now()->addHours((int) config('auth.invite_expiry_hours'));

        DB::table('invites')
            ->whereNull('accepted_at')
            ->whereNull('cancelled_at')
            ->where('expires_at', '>', $cutoff)
            ->update(['expires_at' => $cutoff]);
    }

    public function down(): void
    {
        // The original expiry dates are gone. Rolling back would have to
        // invent them, and inventing a longer life for a credential is not
        // something a down() should do — re-issue the invites instead.
    }
};

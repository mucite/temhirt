<?php

use App\Sms\Segments;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store the billed segment count on every SMS row.
 *
 * `sms_messages` holds one row per recipient, but the SMS gateway bills per
 * segment and Amharic is UCS-2 — 70 characters per segment, 67 once a
 * message goes multipart. Every parent-facing template but
 * announce_general is longer than that, so the normal message is two
 * segments, and an announcement composed at the validator's ceiling
 * (255-char title + 500-char body) is twelve.
 *
 * That mattered because the billing caps counted rows. A school-wide
 * announcement at maximum length reached 800 parents for 800 of the
 * monthly allowance while costing twelve times that in segments — the
 * cap bounded messages but not money. With this column the gates can
 * SUM(segments) and the ceiling becomes a real one.
 *
 * Existing rows are backfilled from their stored body, so historical
 * cost readouts and the current month's bucket are correct on deploy
 * rather than only for rows written after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            // Smallint, not tinyint: the announcement ceiling is 12 today,
            // but a template change shouldn't silently overflow to 255.
            $t->unsignedSmallInteger('segments')->default(1)->after('body');
        });

        // Backfill in chunks — a year of retained rows is too many to
        // materialise at once, and the computation is per-row PHP.
        DB::table('sms_messages')
            ->select('id', 'body')
            ->orderBy('id')
            ->chunk(1000, function ($rows) {
                // One UPDATE per distinct segment count rather than per
                // row: in practice a chunk collapses to two or three
                // values, so this is a couple of statements per chunk.
                $idsBySegments = [];
                foreach ($rows as $row) {
                    $idsBySegments[Segments::count((string) $row->body)][] = $row->id;
                }

                foreach ($idsBySegments as $segments => $ids) {
                    DB::table('sms_messages')
                        ->whereIn('id', $ids)
                        ->update(['segments' => $segments]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropColumn('segments');
        });
    }
};

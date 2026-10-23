<?php

namespace App\Services;

use App\Jobs\DeliverDueSms;
use App\Models\School;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Sms\SmsGateway;
use App\Sms\Segments;
use App\Sms\Templates;
use App\Support\EthiopianPhone;
use App\Support\EthiopianTime;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\Constants\UnitValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The public entry point for sending SMS. Always go through here, never
 * call the SmsGateway implementation directly. This is the only place that:
 *   - logs the attempt to sms_messages BEFORE the gateway call,
 *   - applies the quiet-hour and billing gates,
 *   - updates the row to sent/failed afterwards,
 *   - selects the right body for the recipient's language.
 */
final class SmsService
{
    /**
     * Per-request cache of resolved schools. SmsService is bound as a
     * singleton, so this map persists across calls within the same HTTP
     * request — useful when controllers loop and call `send()` repeatedly
     * (e.g. attendance flagging multiple absent students).
     *
     * @var array<string, ?School>
     */
    private array $schoolCache = [];

    public function __construct(private readonly SmsGateway $gateway) {}

    private function school(string $schoolId): ?School
    {
        return $this->schoolCache[$schoolId] ??= School::find($schoolId);
    }

    /**
     * Resolve the SMS gateway sender ID to use for this school. Walks
     * three layers and returns the first one that holds a real value:
     *
     *   1. The school's own sms_sender column (per-school customisation,
     *      set by platform admins on /admin/schools when the school has
     *      its own approved sender registered with the SMS gateway).
     *   2. The platform-admin row's sms_sender column (admin-editable
     *      platform-wide allocation, the canonical "this is the sender
     *      every school uses unless they have their own").
     *   3. config('services.sms.sender') (env SMS_SENDER — deploy-time
     *      bootstrap before the platform-admin row is configured).
     *
     * Returns null when no sender is configured at any layer. Callers
     * MUST refuse the send up-front in that case — without an allocated
     * sender, the SMS gateway would refuse every row with a generic
     * "rejected" reply that takes hours to diagnose.
     *
     * Single source of truth: callers MUST go through this method so the
     * resolution rule is one function, not four scattered inline lookups.
     */
    public function resolveSender(string $schoolId): ?string
    {
        return $this->school($schoolId)?->effectiveSmsSender()
            ?? School::platformDefaultSender();
    }

    /**
     * Template variables plus the `signSchool` flag Templates reads: false
     * when the school sends from its own sender ID, so the SMS doesn't
     * spend part of its one-segment budget repeating the name the parent
     * already sees as the sender. See Templates::sign().
     */
    public function withSignature(string $schoolId, array $variables): array
    {
        return $variables + [
            'signSchool' => $this->school($schoolId)?->effectiveSmsSender() === null,
        ];
    }

    /**
     * Centralized "no sender allocated" logger. Every call site that
     * refuses a send because resolveSender() returned null calls this
     * exactly once per refusal — so production operators get one
     * laravel.log entry per failed batch with the school id, path, and
     * row count, instead of having to grep for the rendered translation
     * key in error_message columns.
     *
     * Severity is `warning` (not `error`) because a missing sender is a
     * recoverable config issue — admin allocates one on /admin/schools
     * and the next attempt succeeds. `error` would page someone; this
     * shouldn't.
     */
    private static function logSenderMissing(string $path, string $schoolId, int $count = 1): void
    {
        Log::warning('[SMS] sender not allocated — refused', [
            'path' => $path,
            'school_id' => $schoolId,
            'recipients' => $count,
        ]);
    }

    /**
     * Chunked bulk insert into sms_messages. School-wide broadcasts top
     * out around 800 rows today (well under any sane max_allowed_packet),
     * but as schools grow past a few thousand students a single multi-row
     * INSERT can hit MySQL's per-statement limits and starts holding row
     * locks for noticeably longer than necessary. 500/chunk is the
     * conventional sweet spot — large enough that the per-statement
     * overhead is amortized, small enough that any one statement is
     * trivially fast.
     *
     * Single helper so every call site stays a one-liner — the previous
     * shape was `SmsMessage::insert($rows)` scattered five places, all
     * vulnerable to the same scale issue.
     *
     * @param  array<int, array<string,mixed>>  $rows
     */
    private static function bulkInsert(array $rows, int $chunkSize = 500): void
    {
        if (empty($rows)) {
            return;
        }
        if (count($rows) <= $chunkSize) {
            SmsMessage::insert($rows);

            return;
        }
        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            SmsMessage::insert($chunk);
        }
    }

    /**
     * Quiet-hour gate. Returns a reason string when sending is disallowed,
     * or null when it's fine. Two stacked rules:
     *
     *   1. Sunday — schools are closed, parents shouldn't get absence
     *      pings on their day off. Hard block regardless of time.
     *   2. Daily window — outside [SMS_SEND_START_TIME, SMS_SEND_END_TIME)
     *      Africa/Addis_Ababa, the gateway is paused. Defaults to the
     *      06:00–21:00 day (the late evening tail exists so grades and
     *      teacher notes can land in family-together hours, see
     *      Templates::EVENING_PUSH_TYPES); configure via .env.
     *
     * Critical auth templates bypass both rules — the bypass list lives
     * on Templates so all per-template policy is co-located there.
     *
     * @param  ?string  $templateId  Pass the template id where known so
     *                               auth flows can bypass quiet hours.
     */
    public static function quietReason(?string $templateId = null): ?string
    {
        if ($templateId !== null && Templates::bypassesQuietHours($templateId)) {
            return null;
        }

        $now = CarbonImmutable::now('Africa/Addis_Ababa');
        if ($now->dayOfWeek === UnitValue::SUNDAY) {
            return __('sms.quiet.sunday');
        }

        $start = (string) config('services.sms.send_window_start', '06:00');
        $end = (string) config('services.sms.send_window_end', '21:00');
        $nowHm = $now->format('H:i');
        // Lexicographic compare on "HH:MM" matches numeric ordering.
        if ($nowHm < $start || $nowHm >= $end) {
            return __('sms.quiet.afterHours', ['start' => EthiopianTime::format($start), 'end' => EthiopianTime::format($end)]);
        }

        return null;
    }

    /**
     * Per-type quiet rule. The general 06:00–21:00 + Sunday window covers
     * the "no SMS at midnight" case for every template; this method exists
     * so future template-specific gates can layer on top without rewriting
     * call sites.
     *
     * Historical note: absentee SMS used to have an extra noon cutoff
     * ("after 12:00 the school day is more than half over, parent already
     * knows"). That assumption broke down in real schools — teachers who
     * took attendance late (chaotic morning, manual roll-call run-over)
     * found the SMS for genuinely-absent kids silently refused. The
     * absence of a kid on a given day is a permanent fact; sending the
     * notice at 13:00 instead of 11:00 is fine. Dropped.
     */
    public static function quietReasonForType(string $type, ?string $templateId = null): ?string
    {
        return self::quietReason($templateId);
    }

    /** Convenience boolean for views/controllers. */
    public static function isQuietNow(): bool
    {
        return self::quietReason() !== null;
    }

    /**
     * What N billed segments cost us, in birr, VAT included. Prefer this
     * over costEtb() wherever the segment total is known — every row
     * stores its own count, so SUM(segments) is exact where the
     * avg_segments estimate is not.
     */
    public static function costEtbForSegments(int|float $segments): float
    {
        return round($segments * self::segmentCostEtb(), 2);
    }

    /**
     * What N logged messages actually cost us, in birr, VAT included.
     *
     * `sms_messages` holds one row per recipient, but the SMS gateway bills
     * per segment, and Amharic (UCS-2) fits only 70 characters in a
     * single segment — every parent-facing template except
     * announce_general runs past that, so a message is normally two
     * billed segments. Every cost readout must go through here rather
     * than multiplying a row count by the unit rate, which under-reports
     * the real bill by roughly half.
     *
     * Estimate only — it applies the services.sms.avg_segments average.
     * Use costEtbForSegments() when you have the real total.
     *
     * @param  int|float  $messages  row count from sms_messages
     */
    public static function costEtb(int|float $messages): float
    {
        return round($messages * self::billedSegmentsPerMessage() * self::segmentCostEtb(), 2);
    }

    /** Cost of a single billed segment, VAT included. */
    public static function segmentCostEtb(): float
    {
        $unit = (float) config('services.sms.unit_cost_etb', 0.345);
        $vat = 1 + ((float) config('services.sms.vat_pct', 15) / 100);

        return $unit * $vat;
    }

    /** Average billed segments per logged message. See config/services.php. */
    public static function billedSegmentsPerMessage(): float
    {
        return max(1.0, (float) config('services.sms.avg_segments', 2));
    }

    /**
     * Predict what SmsService::send() would do for a fresh call of this
     * template type, right now. Used by controllers that dispatch SMS via
     * a queued job (attendance, announcements) and therefore can't read
     * the actual return value of send() to pick a toast — they have to
     * forecast.
     *
     * Returns one of:
     *   'send'           in send window, gateway will be hit
     *   'defer'          quiet now, scheduled_for=next 06:00 window
     *   'defer-evening'  evening-push type composed before 17:00 OR
     *                    quiet evening-push waiting for the next 17:00
     *   'skip-stale'     same-day-only type whose deferral would land
     *                    on another calendar day — refused as stale
     *                    (an absent_alert at 06:00 the next morning
     *                    is news the parent has already learned)
     *
     * @return 'send'|'defer'|'defer-evening'|'skip-stale'
     */
    public static function previewOutcome(string $type): string
    {
        $isEvening = Templates::isEveningPushType($type);

        if (! self::isQuietNow()) {
            // In-window, but evening-push types still hold until 17:00
            // when composed before that hour.
            if ($isEvening && self::isBeforeEveningPushHour()) {
                return 'defer-evening';
            }

            return 'send';
        }

        // Quiet now. Evening-push types defer to the next 17:00 (skipping
        // Sunday); their toast text differs from the standard "next 06:00"
        // deferral so the school sees the right ETA.
        if ($isEvening) {
            return 'defer-evening';
        }
        if (! Templates::isSameDayOnly($type)) {
            return 'defer';
        }
        $when = self::nextWindowOpen();

        return $when->toDateString() === CarbonImmutable::now('Africa/Addis_Ababa')->toDateString()
            ? 'defer'
            : 'skip-stale';
    }

    /**
     * True if "now" in Addis is strictly before the configured evening-
     * push start hour. Evening-push types (grade, note) composed during
     * this window get deferred to today's evening_push_start time so
     * the SMS lands when the family is together.
     */
    public static function isBeforeEveningPushHour(): bool
    {
        $now = CarbonImmutable::now('Africa/Addis_Ababa');
        [$h, $m] = self::eveningPushHourMinutes();

        return $now->lt($now->setTime($h, $m, 0));
    }

    /** @return array{0:int,1:int} Hour + minute parsed from config. */
    private static function eveningPushHourMinutes(): array
    {
        [$h, $m] = explode(':', (string) config('services.sms.evening_push_start', '17:00'));

        return [(int) $h, (int) $m];
    }

    /**
     * Today's evening_push_start time in Addis. Caller decides whether
     * to use it (in-window pre-defer) or fall through to nextEveningOpen
     * for the cross-day case.
     */
    public static function eveningPushOpenToday(): CarbonImmutable
    {
        [$h, $m] = self::eveningPushHourMinutes();

        return CarbonImmutable::now('Africa/Addis_Ababa')->setTime($h, $m, 0);
    }

    /**
     * Next valid evening_push_start moment. Mirrors nextWindowOpen() but
     * targets 17:00 instead of 06:00, and skips Sundays the same way.
     * Used by evening-push types when after-hours composes still need
     * to land in evening — Saturday 22:00 grade defers to Monday 17:00,
     * not Monday 06:00.
     */
    public static function nextEveningOpen(): CarbonImmutable
    {
        $now = CarbonImmutable::now('Africa/Addis_Ababa');
        [$h, $m] = self::eveningPushHourMinutes();

        $candidate = $now->setTime($h, $m, 0);
        if ($candidate->lessThanOrEqualTo($now)) {
            $candidate = $candidate->addDay();
        }
        while ($candidate->dayOfWeek === UnitValue::SUNDAY) {
            $candidate = $candidate->addDay();
        }

        return $candidate;
    }

    /**
     * Human-readable label for the next evening-push window — same shape
     * as nextWindowOpenLabel() but pointed at 17:00 instead of 06:00.
     */
    public static function nextEveningOpenLabel(): string
    {
        $when = self::nextEveningOpen();
        $now = CarbonImmutable::now('Africa/Addis_Ababa');
        $time = EthiopianTime::format($when);

        if ($when->toDateString() === $now->toDateString()) {
            return __('sms.window.todayAt', ['time' => $time]);
        }
        if ($when->toDateString() === $now->addDay()->toDateString()) {
            return __('sms.window.tomorrowAt', ['time' => $time]);
        }

        return __('sms.window.dayAt', [
            'day' => ec_date($when, 'weekday'),
            'time' => $time,
        ]);
    }

    /**
     * The next moment the daily SMS window opens, in Addis Ababa time.
     * Used by SmsService::send() to set scheduled_for, and by views to
     * tell the user "delivers at :time" in a human-readable shape.
     *
     * Skips Sundays — if today is Saturday after 21:00, returns Monday
     * 06:00. Same algorithm the deliver-scheduled-sms scheduler uses to
     * decide whether it's currently inside the window.
     */
    public static function nextWindowOpen(): CarbonImmutable
    {
        $now = CarbonImmutable::now('Africa/Addis_Ababa');
        [$h, $m] = array_map(
            fn ($x) => (int) $x,
            explode(':', (string) config('services.sms.send_window_start', '06:00'))
        );

        $candidate = $now->setTime($h, $m, 0);
        if ($candidate->lessThanOrEqualTo($now)) {
            $candidate = $candidate->addDay();
        }
        // Skip over Sundays — the rest day is preserved even when deferring.
        while ($candidate->dayOfWeek === UnitValue::SUNDAY) {
            $candidate = $candidate->addDay();
        }

        return $candidate;
    }

    /**
     * Human-readable label for the next time SMS will go out. Used in the
     * toast and quiet-hour banner copy so principals/teachers see "delivers
     * tomorrow at 06:00" instead of a raw timestamp. Three buckets:
     *
     *   - same-day (i.e. now is before 06:00 today)  → "today at 06:00"
     *   - +1 day                                     → "tomorrow at 06:00"
     *   - +2 days (Sat after-hours → Mon, etc.)      → "Monday at 06:00"
     */
    public static function nextWindowOpenLabel(): string
    {
        $when = self::nextWindowOpen();
        $now = CarbonImmutable::now('Africa/Addis_Ababa');
        $time = EthiopianTime::format($when);

        if ($when->toDateString() === $now->toDateString()) {
            return __('sms.window.todayAt', ['time' => $time]);
        }
        if ($when->toDateString() === $now->addDay()->toDateString()) {
            return __('sms.window.tomorrowAt', ['time' => $time]);
        }

        return __('sms.window.dayAt', [
            'day' => ec_date($when, 'weekday'),
            'time' => $time,
        ]);
    }

    /**
     * Build the column dict that every sms_messages row shares — id, the
     * five identity columns, the audit pair, and a populated created_at
     * for batch insert() paths. Callers add `status`, `error_message`,
     * and `provider_ref` themselves with the array-merge operator. Cuts
     * the 8 hand-written variants in this class down to one definition;
     * adding a new column to sms_messages now means editing one place.
     *
     * @return array<string, mixed>
     */
    private static function newSmsRow(
        string $schoolId,
        string $recipientName,
        string $recipientPhone,
        string $body,
        string $type,
        ?string $relatedId,
        ?string $sentBy,
        ?string $id = null,
    ): array {
        return [
            'id' => $id ?? (string) Str::uuid(),
            'school_id' => $schoolId,
            'recipient_name' => $recipientName,
            'recipient_phone' => $recipientPhone,
            'body' => $body,
            // Stamped at composition time so the billing gates can
            // SUM(segments) instead of counting rows — a row is not a
            // fixed amount of money, a segment is. See App\Sms\Segments.
            'segments' => Segments::count($body),
            'type' => $type,
            'related_id' => $relatedId,
            'sent_by' => $sentBy,
            'created_at' => now(),
        ];
    }

    /**
     * Bulk-insert N skipped/failed rows and return the broadcast-shaped
     * result. Used by both broadcast() and sendPerRecipient() when a
     * whole-batch gate (quiet hours, plan inactive, plan overshoot)
     * refuses the send up-front.
     *
     * @param  iterable<int, array{name:string, phone:string, body:string, relatedId?:?string}>  $recipients
     *                                                                                                        Each must already carry a rendered body and a relatedId
     *                                                                                                        (broadcast passes null for the latter; that's fine).
     * @return array{total:int, succeeded:int, failed:int}
     */
    private static function bulkLogAndReturn(
        iterable $recipients,
        string $schoolId,
        string $type,
        ?string $sentBy,
        string $status,
        string $reason,
        ?CarbonImmutable $scheduledFor = null,
    ): array {
        $rows = [];
        foreach ($recipients as $r) {
            $rows[] = self::newSmsRow(
                $schoolId, $r['name'], $r['phone'], $r['body'],
                $type, $r['relatedId'] ?? null, $sentBy,
            ) + [
                'status' => $status,
                'error_message' => $reason,
                'scheduled_for' => $scheduledFor?->setTimezone('UTC'),
            ];
        }
        self::bulkInsert($rows);

        // Treat 'scheduled' rows as a successful soft-delivery so the
        // controller's toast logic doesn't read "all failed". Only true
        // refusals (skipped / failed) count toward $failed.
        $count = count($rows);
        if ($status === 'scheduled') {
            return ['total' => $count, 'succeeded' => $count, 'failed' => 0, 'deferred' => $count];
        }

        return ['total' => $count, 'succeeded' => 0, 'failed' => $count];
    }

    /**
     * Per-recipient daily cap. No matter the template, we won't push more
     * than this many SMS to the same phone in a 24h rolling window from
     * the same school. Sized so a normal day (1 absence + 2 grades +
     * 1 announcement = 4) sits well under the cap, but a runaway
     * principal-side click loop can't exhaust the family's SMS patience.
     *
     * The list of types exempt from this cap (welcome, custom) lives on
     * Templates::bypassesDailyCap() with the rest of the per-type policy.
     */
    public const RECIPIENT_DAILY_CAP = 8;

    /**
     * Per-recipient anti-spam counters in a single SQL aggregate. Replaces
     * the previous pair (recentlySentSameType EXISTS + dailyCountTo COUNT)
     * which fired two indexed queries per send. With this, the two values
     * come from one indexed scan over the same (school_id, recipient_phone)
     * range — the daily window subsumes the cooldown window in every
     * realistic config.
     *
     * @return array{cooldownHits:int, dailyCount:int}
     */
    private function gateCounts(string $schoolId, string $phone, string $type, int $cooldownMinutes): array
    {
        $now = now();
        $dailyThreshold = $now->copy()->subDay();
        $cooldownThreshold = $cooldownMinutes > 0
            ? $now->copy()->subMinutes($cooldownMinutes)
            : null;
        // Older of the two windows bounds the SQL scan; the SUM(CASE ...)
        // expressions split the result back into the two counters.
        $oldest = $cooldownThreshold !== null && $cooldownThreshold->lt($dailyThreshold)
            ? $cooldownThreshold
            : $dailyThreshold;

        $row = DB::table('sms_messages')
            ->where('school_id', $schoolId)
            ->where('recipient_phone', $phone)
            ->whereIn('status', ['sent', 'pending', 'delivered'])
            ->where('created_at', '>=', $oldest)
            ->selectRaw(
                'SUM(CASE WHEN type = ? AND created_at >= ? THEN 1 ELSE 0 END) AS cooldown_hits, '.
                'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS daily_count',
                [$type, $cooldownThreshold ?? $now, $dailyThreshold]
            )
            ->first();

        return [
            'cooldownHits' => (int) ($row->cooldown_hits ?? 0),
            'dailyCount' => (int) ($row->daily_count ?? 0),
        ];
    }

    /**
     * Batch version of gateCounts() — one query for many phones in the
     * same school, returning a map keyed by phone. Used by broadcast()
     * and sendPerRecipient() to replace per-recipient EXISTS+COUNT loops.
     *
     * @param  array<int,string>  $phones
     * @return array<string, array{cooldownHits:int, dailyCount:int}>
     */
    private function gateCountsBatch(string $schoolId, array $phones, string $type, int $cooldownMinutes): array
    {
        $phones = array_values(array_unique($phones));
        if (empty($phones)) {
            return [];
        }

        $now = now();
        $dailyThreshold = $now->copy()->subDay();
        $cooldownThreshold = $cooldownMinutes > 0
            ? $now->copy()->subMinutes($cooldownMinutes)
            : null;
        $oldest = $cooldownThreshold !== null && $cooldownThreshold->lt($dailyThreshold)
            ? $cooldownThreshold
            : $dailyThreshold;

        $rows = DB::table('sms_messages')
            ->where('school_id', $schoolId)
            ->whereIn('recipient_phone', $phones)
            ->whereIn('status', ['sent', 'pending', 'delivered'])
            ->where('created_at', '>=', $oldest)
            ->groupBy('recipient_phone')
            ->selectRaw(
                'recipient_phone, '.
                'SUM(CASE WHEN type = ? AND created_at >= ? THEN 1 ELSE 0 END) AS cooldown_hits, '.
                'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS daily_count',
                [$type, $cooldownThreshold ?? $now, $dailyThreshold]
            )
            ->get();

        $out = [];
        foreach ($phones as $p) {
            $out[$p] = ['cooldownHits' => 0, 'dailyCount' => 0];
        }
        foreach ($rows as $r) {
            $out[$r->recipient_phone] = [
                'cooldownHits' => (int) $r->cooldown_hits,
                'dailyCount' => (int) $r->daily_count,
            ];
        }

        return $out;
    }

    /**
     * Tell a newly KYC-verified school's principal they can subscribe.
     * Shared by the admin Verify button and `php artisan school:verify`.
     *
     * Phone is the verified channel (confirmed during onboarding OTP), so
     * SMS is the right surface. Goes to the earliest active principal or
     * admin, falling back to the school's own phone. Outside the send
     * window it queues for the next one — a short delay is fine, the
     * dashboard banner clears immediately either way.
     *
     * Returns null when there's nobody to text.
     *
     * @return array{id:string, ok:bool, error?:?string, deferred?:true, scheduledFor?:CarbonImmutable}|null
     */
    public function sendSchoolVerifiedNotice(School $school): ?array
    {
        $principal = TenantContext::runWithout(fn () => User::where('school_id', $school->id)
            ->whereIn('role', ['principal', 'admin'])
            ->whereNull('deactivated_at')
            ->orderBy('created_at')
            ->first());
        if (! $principal || ! ($principal->phone || $school->phone)) {
            return null;
        }

        return TenantContext::runWithout(fn () => $this->send(
            $school->id,
            $principal->name,
            $principal->phone ?? $school->phone,
            'school_verified_notice',
            [
                'name' => explode(' ', $principal->name)[0],
                'schoolName' => $school->name,
            ],
            'am',
            $school->id,
            $principal->id,
        ));
    }

    /**
     * Send one SMS using a template.
     *
     * Three outcome shapes:
     *   ok=true,  no deferred  → handed to the gateway in this request
     *   ok=true,  deferred=true → row stored as 'scheduled' for next window;
     *                             the deliver-scheduled-sms task fires it
     *   ok=false                → policy/billing refusal or bad phone
     *
     * @return array{id:string, ok:bool, error?:?string, deferred?:true, scheduledFor?:CarbonImmutable}
     */
    public function send(
        string $schoolId,
        string $recipientName,
        string $recipientPhone,
        string $templateId,
        array $variables,
        string $language = 'am',
        ?string $relatedId = null,
        ?string $sentBy = null,
    ): array {
        $variables = $this->withSignature($schoolId, $variables);
        $body = Templates::render($templateId, $variables, $language);
        // What is kept: the same text with a verification or reset code masked. $body, unmasked,
        // is what the gateway sends.
        $storedBody = Templates::maskSecrets($templateId, $body, $variables);
        $smsId = (string) Str::uuid();
        $type = Templates::meta($templateId)['type'];
        $sender = $this->resolveSender($schoolId);

        // Bad-phone gate writes an audit row before bailing. Compliance
        // requirement: every send attempt must produce a log entry, even
        // when we refuse before the gateway ever sees it. Storing the raw
        // phone (not the normalized null) keeps the row honest about what
        // was actually attempted.
        // Strict normalize first — canonical mobile produces the
        // 10-digit local form the rest of the app stores and filters on.
        // Borderline shapes (over-long numbers, landlines)
        // fall through to the permissive E.164 helper so the SMS gateway
        // can decide validity rather than us blanket-refusing here.
        $phone = EthiopianPhone::normalize($recipientPhone)
            ?? EthiopianPhone::toLenientE164($recipientPhone);
        if (! $phone) {
            $reason = __('sms.error.invalidPhone');
            SmsMessage::create(self::newSmsRow(
                $schoolId, $recipientName, $recipientPhone, $storedBody, $type, $relatedId, $sentBy, $smsId,
            ) + ['status' => 'failed', 'error_message' => $reason, 'scheduled_for' => null]);

            return ['id' => $smsId, 'ok' => false, 'error' => $reason];
        }

        // Closure binds the unchanging identity columns once so each gate
        // branch only spells out the status + error message that differs.
        $row = fn (string $status, ?string $err = null, ?CarbonImmutable $when = null) => self::newSmsRow(
            $schoolId, $recipientName, $phone, $storedBody, $type, $relatedId, $sentBy, $smsId,
        ) + ['status' => $status, 'error_message' => $err, 'scheduled_for' => $when];

        // Sender-allocation gate. resolveSender() returns null when no
        // approved sender ID is configured for this school OR the
        // platform — without one, the SMS gateway refuses every row with a
        // generic rejection that's hard to diagnose. Refuse here and
        // surface a clear reason in the SMS log instead.
        if ($sender === null) {
            self::logSenderMissing('send', $schoolId);
            $reason = __('sms.error.senderNotAllocated');
            SmsMessage::create($row('failed', $reason));

            return ['id' => $smsId, 'ok' => false, 'error' => $reason];
        }

        // Quiet-hour gate. Two outcomes:
        //   - "deferable" reason (after-hours on a weekday/Saturday): write
        //     status='scheduled' + scheduled_for=next 06:00 Addis. The
        //     deliver-scheduled-sms task picks it up when the window opens
        //     and runs the gateway call. The school sees their action
        //     succeed end-to-end without a second click.
        //   - "hard refusal" reason (Sunday): a full day off-grid + a
        //     Monday-morning batch from a Sunday compose would feel like
        //     spam to parents. Stay status='skipped'.
        // The previous skip-everything path also feared "Sunday-decided
        // message may be wrong by Monday"; that argument applies cleanly
        // to fees/announcements but doesn't to attendance. Once the
        // scheduler can cancel-on-write or supersede, we can revisit.
        if ($quiet = self::quietReasonForType($type, $templateId)) {
            // Engagement-first: defer the row to the next valid window so
            // the school's action succeeds and the platform manages timing.
            // The deliver-scheduled-sms task picks it up at 06:00 the next
            // open day. Storage is naïve DATETIME (no tz); the app runs UTC
            // so we convert at the boundary or the worker's now() compare
            // sees the Addis time 3h in the future and never picks the row.
            //
            // Type-aware target: evening-push types (grade, note) defer to
            // the next 17:00 instead of 06:00 — even when composed late at
            // night, the parent should still read the SMS when the kid is
            // home, not at sunrise. Other types use the standard 06:00.
            //
            // Carve-out: types in Templates::SAME_DAY_DEFERRAL_TYPES lose
            // meaning across calendar days — sending "Liya was absent
            // yesterday" at 06:00 the next morning is archaeology, not
            // news. If today's window has already closed for one of these,
            // skip instead of scheduling.
            $when = Templates::isEveningPushType($type)
                ? self::nextEveningOpen()
                : self::nextWindowOpen();
            $crossesDay = Templates::isSameDayOnly($type)
                && $when->toDateString() !== CarbonImmutable::now('Africa/Addis_Ababa')->toDateString();

            if ($crossesDay) {
                SmsMessage::create($row('skipped', $quiet));

                return ['id' => $smsId, 'ok' => false, 'error' => $quiet];
            }

            SmsMessage::create($row('scheduled', $quiet, $when->setTimezone('UTC')));

            return [
                'id' => $smsId,
                'ok' => true,
                'deferred' => true,
                'scheduledFor' => $when,
            ];
        }

        // In-window, but evening-push types (grade, note) hold until
        // ~17:00 so the parent reads the SMS when the family is together.
        // Composed at 11:00 a low grade lands at 17:00; composed at 18:00
        // it fires immediately (still in window). Skip the bypass list
        // (auth flows etc.) — those should never be held back.
        if (Templates::isEveningPushType($type)
            && ! Templates::bypassesQuietHours($templateId)
            && self::isBeforeEveningPushHour()
        ) {
            $when = self::eveningPushOpenToday();
            $reason = __('sms.window.eveningPush', ['time' => EthiopianTime::format($when)]);
            SmsMessage::create($row('scheduled', $reason, $when->setTimezone('UTC')));

            return [
                'id' => $smsId,
                'ok' => true,
                'deferred' => true,
                'scheduledFor' => $when,
            ];
        }

        // Anti-spam gates: per-type cooldown + per-recipient daily cap.
        // Both counters come from one combined query (gateCounts) instead
        // of the previous EXISTS + COUNT pair. Same `skipped` status
        // semantics as the quiet-hour gate — we held it back on purpose,
        // the gateway never saw the request.
        $cooldown = Templates::cooldownMinutesFor($type);
        $counts = $this->gateCounts($schoolId, $phone, $type, $cooldown);

        if ($cooldown > 0 && $counts['cooldownHits'] > 0) {
            $reason = __('sms.gate.cooldown', ['minutes' => $cooldown]);
            SmsMessage::create($row('skipped', $reason));

            return ['id' => $smsId, 'ok' => false, 'error' => $reason];
        }

        if (! Templates::bypassesDailyCap($type)
            && $counts['dailyCount'] >= self::RECIPIENT_DAILY_CAP) {
            $reason = __('sms.gate.dailyCap', ['cap' => self::RECIPIENT_DAILY_CAP]);
            SmsMessage::create($row('skipped', $reason));

            return ['id' => $smsId, 'ok' => false, 'error' => $reason];
        }

        // Billing gate — refuse to call gateway if plan inactive.
        $plan = BillingGate::status($schoolId);
        if (! $plan['active']) {
            SmsMessage::create($row('failed', $plan['reason']));

            return ['id' => $smsId, 'ok' => false, 'error' => $plan['reason']];
        }

        SmsMessage::create($row('pending'));

        $result = $this->gateway->send($phone, $body, $sender);

        SmsMessage::where('id', $smsId)->update([
            'status' => $result['success'] ? 'sent' : 'failed',
            'provider_ref' => $result['providerRef'] ?? null,
            'error_message' => $result['error'] ?? null,
            'provider_error' => $result['providerError'] ?? null,
            'sent_at' => $result['success'] ? now() : null,
        ]);

        // If this single send landed past the monthly cap, deduct its
        // segments from the top-up balance. Only paid plans have a topup
        // ledger — trial sends never touch this path.
        if ($result['success']) {
            $this->chargeTopupIfApplicable($schoolId, $plan, Segments::count($body));
        }

        return ['id' => $smsId, 'ok' => $result['success'], 'error' => $result['error'] ?? null];
    }

    /**
     * Apply per-send overage charging only when the school is on a paid
     * plan with a known monthly counter. Centralised so deliverDue() and
     * the inline send() path share one rule and phpstan only sees the
     * "is this trial?"/"isset monthlyUsed?" shape twice in the file.
     *
     * @param  array<string, mixed>  $plan  BillingGate::status() return
     */
    private function chargeTopupIfApplicable(string $schoolId, array $plan, int $succeededSegments): void
    {
        if (($plan['plan'] ?? null) !== 'trial' && isset($plan['monthlyUsed'])) {
            $this->chargeTopupOverage($schoolId, (int) $plan['monthlyUsed'], $succeededSegments);
        }
    }

    /**
     * Run by the hourly deliver-scheduled-sms sweep in routes/console.php
     * and by the DeliverDueSms job when a row becomes due between sweeps.
     * Claims due 'scheduled' rows atomically, then groups them by school
     * and submits one bulk gateway call per school — turning N HTTP
     * round-trips into one-per-school. The throughput unlock matters
     * most for evening-push storms: every grade/note across every school
     * converges on 17:00 today, and per-row sends couldn't drain that
     * before the 21:00 window close on a multi-school platform.
     *
     * Once a campaign is handed to the SMS gateway, the operator paces
     * delivery to Ethio Telecom on their side at the carrier's accepted
     * gateway rate — we don't have to re-invent rate limiting. So we
     * fire fewer/bigger HTTP calls and trust the downstream queue.
     *
     * Default batch=500 sized to the gateway's safe per-call payload
     * (their bulk endpoint comfortably handles a few hundred items per
     * POST). A multi-school 17:00 storm typically drains in one pass;
     * a school with a full batch sets 'more' and DeliverDueSms re-runs.
     * NOT a foot-to-foot per-row loop — the bulk-per-school grouping is the whole point.
     *
     * Schools with exactly one row in the tick fall through to /api/send
     * because the gateway's bulk endpoint misbehaves on single-entry
     * payloads (same constraint sendPerRecipient already handles).
     *
     * Trade-off vs the old per-row send: the bulk endpoint reports a
     * single campaign-level ack, not per-recipient status. We mark all
     * rows in the campaign 'sent' on success and rely on the gateway's
     * downstream delivery-report webhook for individual failures (which
     * the gateway records against the shared provider_ref/campaignId).
     *
     * Returns counts so the scheduler can log a one-line summary.
     *
     * @return array{claimed:int, sent:int, failed:int, more:bool}
     */
    public function deliverDue(int $batch = 500): array
    {
        // The scheduler ticks every day 06:00–21:00 inclusive; Sunday and
        // the 21:00 tick itself are still quiet. Nothing that bypasses
        // quiet hours is ever scheduled, so the general rule applies.
        if (self::quietReason() !== null) {
            return ['claimed' => 0, 'sent' => 0, 'failed' => 0, 'more' => false];
        }

        // Cross-tenant scan — running on the platform side, not inside a
        // school request. Bypass BelongsToSchool's read scope. Rows are
        // fetched per school: one global "oldest N" let a single capped
        // school's backlog fill every batch, tick after tick, so no other
        // school's due rows were ever picked up.
        $due = TenantContext::runWithout(function () use ($batch) {
            $schoolIds = SmsMessage::query()
                ->where('status', 'scheduled')
                ->where('scheduled_for', '<=', now())
                ->distinct()
                ->pluck('school_id');

            return $schoolIds->flatMap(fn ($schoolId) => SmsMessage::query()
                ->where('school_id', $schoolId)
                ->where('status', 'scheduled')
                ->where('scheduled_for', '<=', now())
                ->orderBy('scheduled_for')
                ->limit($batch)
                ->get(['id', 'school_id', 'recipient_phone', 'body', 'segments', 'type', 'created_at'])
            )->values();
        });

        if ($due->isEmpty()) {
            return ['claimed' => 0, 'sent' => 0, 'failed' => 0, 'more' => false];
        }

        // Drop stale rows BEFORE the per-school billing/cap loop.
        // A row composed Wed 11:00 with a grade 48h window that stalled
        // through Wed-Thu-Fri rollovers is no longer useful — parents
        // already heard from the kid. Mark 'skipped' with a clear
        // reason and let them fall out of the queue. This caps the
        // rollover loop at one or two retries instead of indefinite,
        // which matters once the platform has many schools at scale
        // (100 students per school × N schools, all converging on the
        // same gateway windows, will produce occasional same-day
        // overflow that must NOT linger past relevance).
        $staleIds = $due->filter(fn ($r) => self::isStaleRow($r))->pluck('id')->all();
        if (! empty($staleIds)) {
            TenantContext::runWithout(fn () => SmsMessage::query()
                ->whereIn('id', $staleIds)
                ->where('status', 'scheduled')
                ->update([
                    'status' => 'skipped',
                    'error_message' => 'Message expired before delivery, past its freshness window',
                ])
            );
            $due = $due->reject(fn ($r) => in_array($r->id, $staleIds, true));
        }

        if ($due->isEmpty()) {
            return ['claimed' => 0, 'sent' => 0, 'failed' => 0, 'more' => false];
        }

        $sent = 0;
        $failed = 0;
        $claimed = 0;
        // A school whose whole batch fit its budget may have more due rows
        // behind it. DeliverDueSms re-runs on this instead of leaving the
        // tail for the next hourly sweep.
        $more = false;

        // Per-school loop: each school has its own billing plan, its own
        // daily/monthly cap, and its own approved sender ID. We never
        // claim more rows than the school's effectiveRemaining for today
        // — the rest stays status='scheduled' and the 21:01 rollover
        // sweep bumps scheduled_for by +24h. That's the safety against
        // the carryover-stack scenario: yesterday's 800 undelivered +
        // today's 800 fresh would otherwise blow past the 1000/day cap.
        foreach ($due->groupBy('school_id') as $schoolId => $schoolDue) {
            $plan = BillingGate::status($schoolId);

            // Two flavours of "not active": deferrable vs dead.
            //   - paid_monthly_exhausted = cap hit (daily or monthly) on
            //     an otherwise-paid plan. The cap resets — daily at
            //     midnight, monthly at the next billing cycle, or any
            //     time on top-up purchase — so the rows must NOT fail.
            //     Leave them status='scheduled' and let the 21:01
            //     rollover bump scheduled_for by +24h.
            //   - everything else (paid_expired, trial_expired,
            //     suspended, missing, paid_grace exhausted) means the
            //     school has lost its right to send for the foreseeable
            //     future. Mark failed so the rows leave the queue
            //     instead of rolling forever.
            $capDeferrable = $plan['state'] === BillingGate::STATE_PAID_MONTHLY_EXHAUSTED;

            if (! $plan['active']) {
                if ($capDeferrable) {
                    // Cap hit but plan otherwise valid; leave scheduled.
                    continue;
                }
                $failedIds = $schoolDue->pluck('id')->all();
                $reason = $plan['reason'] ?: 'plan inactive at delivery time';
                TenantContext::runWithout(fn () => SmsMessage::query()
                    ->whereIn('id', $failedIds)
                    ->where('status', 'scheduled')
                    ->update([
                        'status' => 'failed',
                        'error_message' => $reason,
                    ])
                );
                $claimed += $schoolDue->count();
                $failed += $schoolDue->count();

                continue;
            }

            // Active plan. Cap-aware partial claim: effectiveRemaining
            // for paid is min(dailyRemaining, monthlyRemaining + topup);
            // for trial it's smsCap - smsUsed. We never claim more than
            // this number — the rest stays scheduled and rolls forward.
            $remaining = self::remainingSendsForToday($plan);
            if ($remaining <= 0) {
                // Defensive: an active plan with 0 remaining shouldn't
                // happen (it would imply !active above) but skipping is
                // the safe thing if it ever does.
                continue;
            }

            // Fill the remaining budget by segments, not by row count.
            // $remaining is what the school can still be billed for
            // today, and rows vary from one segment to twelve — taking
            // N rows would overshoot on long messages and under-use the
            // budget on short ones. Rows that don't fit stay 'scheduled'
            // and roll to the next tick.
            $budget = $remaining;
            $sendable = $schoolDue->takeWhile(function ($row) use (&$budget) {
                $cost = max(1, (int) $row->segments);
                if ($cost > $budget) {
                    return false;
                }
                $budget -= $cost;

                return true;
            });
            if ($sendable->isEmpty()) {
                // The head of the queue is a message too large for what's
                // left today. Stopping here (rather than skipping past it)
                // keeps delivery in scheduled_for order and lets tomorrow's
                // fuller budget carry it.
                continue;
            }
            $sendableIds = $sendable->pluck('id')->all();
            if ($schoolDue->count() >= $batch && $sendable->count() === $schoolDue->count()) {
                $more = true;
            }

            // Atomic batch claim, restricted to the cap-fitting subset.
            TenantContext::runWithout(fn () => SmsMessage::query()
                ->whereIn('id', $sendableIds)
                ->where('status', 'scheduled')
                ->update(['status' => 'pending'])
            );

            // Re-fetch claimed-by-us rows. A racing tick that won the
            // claim on some of these IDs would have left them in a state
            // we don't own; the WHERE status='pending' here returns only
            // rows we successfully flipped (or that were already pending
            // and waiting on us — same effective ownership under the
            // withoutOverlapping(10) lock).
            $schoolRows = TenantContext::runWithout(fn () => SmsMessage::query()
                ->whereIn('id', $sendableIds)
                ->where('status', 'pending')
                ->get(['id', 'school_id', 'recipient_phone', 'body', 'segments'])
            );

            $count = $schoolRows->count();
            if ($count === 0) {
                continue;
            }
            $claimed += $count;

            $sender = $this->resolveSender($schoolId);

            // Sender-allocation gate at delivery time. A row composed
            // before the school had a sender allocated would otherwise
            // hit the SMS gateway with a generic rejection here — flip the
            // claimed batch to 'failed' with the clear reason so admins
            // know to allocate a sender, not chase phantom phone errors.
            if ($sender === null) {
                self::logSenderMissing('deliverDue', $schoolId, $count);
                $reason = __('sms.error.senderNotAllocated');
                TenantContext::runWithout(fn () => SmsMessage::query()
                    ->whereIn('id', $schoolRows->pluck('id'))
                    ->where('status', 'pending')
                    ->update(['status' => 'failed', 'error_message' => $reason])
                );
                $failed += $count;

                continue;
            }

            // Route by chunk size: the bulk endpoint is the throughput
            // path for 2+ rows, but it misbehaves on a single-entry
            // payload (same the SMS gateway constraint sendPerRecipient
            // already escapes via /api/send). Skipping this branch
            // would silently 401 every "one straggler row left" tick.
            if ($count === 1) {
                $only = $schoolRows->first();
                $result = $this->gateway->send($only->recipient_phone, $only->body, $sender);
                $providerRef = $result['providerRef'] ?? null;
            } else {
                $items = $schoolRows->map(fn ($r) => [
                    'phone' => $r->recipient_phone,
                    'body' => $r->body,
                ])->all();
                $result = $this->gateway->bulkSendPersonalized($items, $sender);
                $providerRef = $result['campaignId'] ?? null;
            }

            $claimedIds = $schoolRows->pluck('id')->all();
            if ($result['success']) {
                TenantContext::runWithout(fn () => SmsMessage::query()
                    ->whereIn('id', $claimedIds)
                    ->update([
                        'status' => 'sent',
                        'provider_ref' => $providerRef,
                        'sent_at' => now(),
                        // Clear the deferral reason that was written
                        // when the row was scheduled ("Held until
                        // 17:00…", "Outside the daily SMS window…").
                        // Once the row sends successfully the reason
                        // is just stale audit residue — and the
                        // /sms-log view renders any non-empty
                        // error_message in red, which makes a sent
                        // row look like a partial failure.
                        'error_message' => null,
                    ])
                );
                $sent += $count;
                $this->chargeTopupIfApplicable(
                    $schoolId,
                    $plan,
                    (int) $schoolRows->sum(fn ($r) => max(1, (int) $r->segments)),
                );
            } else {
                TenantContext::runWithout(fn () => SmsMessage::query()
                    ->whereIn('id', $claimedIds)
                    ->update([
                        'status' => 'failed',
                        'error_message' => $result['error'] ?? 'bulk gateway send failed',
                        'provider_error' => $result['providerError'] ?? null,
                    ])
                );
                $failed += $count;
            }
        }

        return ['claimed' => $claimed, 'sent' => $sent, 'failed' => $failed, 'more' => $more];
    }

    /**
     * How many SMS this school can still send today — the same "what
     * fits" number sendPerRecipient checks at compose time. For paid
     * plans this is min(dailyRemaining, monthlyRemaining + topupBalance);
     * for trial it's smsCap - smsUsed. Returns 0 when the plan is
     * inactive so callers can short-circuit cleanly.
     *
     * Used by deliverDue() to cap each school's claim at delivery time —
     * stops yesterday's deferred backlog + today's fresh sends from
     * compounding past the daily cap when both fight for the same
     * 17:00–21:00 window after a rollover.
     *
     * @param  array<string, mixed>  $plan  BillingGate::status() return
     */
    /**
     * True if the row's freshness window has elapsed since composition.
     * Templates::freshnessWindowMinutesFor returns null for types that
     * never expire (security alerts, fee reminders); those always
     * return false here. Reads created_at from the row, which the
     * deliverDue fetch is responsible for selecting.
     */
    private static function isStaleRow(SmsMessage $msg): bool
    {
        $window = Templates::freshnessWindowMinutesFor((string) $msg->type);
        if ($window === null) {
            return false;
        }

        // The clock starts when the message could first have gone out,
        // not when it was written: a Saturday-21:30 announcement held to
        // Monday 06:00 is 32.5h old on arrival and used to expire unsent.
        return now()->greaterThan(self::firstSendableAt($msg->created_at)->addMinutes($window));
    }

    /**
     * First moment at or after $at that's inside the send window on a
     * non-Sunday, in Addis time.
     */
    private static function firstSendableAt(\DateTimeInterface $at): CarbonImmutable
    {
        $t = CarbonImmutable::instance($at)->setTimezone('Africa/Addis_Ababa');
        [$sh, $sm] = array_map('intval', explode(':', (string) config('services.sms.send_window_start', '06:00')));
        [$eh, $em] = array_map('intval', explode(':', (string) config('services.sms.send_window_end', '21:00')));

        $start = $t->setTime($sh, $sm, 0);
        if ($t->dayOfWeek !== UnitValue::SUNDAY && $t->gte($start) && $t->lt($t->setTime($eh, $em, 0))) {
            return $t;
        }

        $candidate = $t->lt($start) ? $start : $start->addDay();
        while ($candidate->dayOfWeek === UnitValue::SUNDAY) {
            $candidate = $candidate->addDay();
        }

        return $candidate;
    }

    private static function remainingSendsForToday(array $plan): int
    {
        if (! ($plan['active'] ?? false)) {
            return 0;
        }

        if (($plan['plan'] ?? null) === 'trial') {
            $cap = (int) ($plan['smsCap'] ?? 0);
            $used = (int) ($plan['smsUsed'] ?? 0);

            return max(0, $cap - $used);
        }

        return max(0, (int) ($plan['effectiveRemaining'] ?? 0));
    }

    /**
     * Resend an expired SMS by writing a fresh row that goes through the
     * normal queue. The original 'skipped' row is intentionally untouched
     * so the audit trail keeps the freshness pledge intact, and the new
     * row's created_at is now() — its freshness window starts from this
     * moment, not the long-stale composition time.
     *
     * Same gates as a fresh send():
     *   - quiet hours (Sunday or outside 06:00–21:00) → defer to next window
     *   - evening-push type composed before 17:00 → defer to today 17:00
     *   - same-day-only type whose deferral would cross calendar days →
     *     refuse (an absent_alert resent at 22:00 to land at 06:00
     *     tomorrow is archaeology)
     *
     * The resend respects timing rules instead of bypassing them — the
     * principal acknowledged the original miss but parents still benefit
     * from the design intent (e.g., grades land at 17:00 with the family
     * together, not at 09:00 while everyone's at work and school).
     *
     * @return array{ok:bool, id?:string, deferred?:bool, when?:CarbonImmutable, whenLabel?:string, reason?:string}
     */
    public function resendExpired(SmsMessage $stale, ?string $sentBy = null): array
    {
        $type = (string) $stale->type;

        $outcome = self::previewOutcome($type);
        if ($outcome === 'skip-stale') {
            // Same-day-only type past the same-day window — resending
            // would just produce another stale row. Refuse cleanly.
            return ['ok' => false, 'reason' => 'same-day-only'];
        }

        $when = match ($outcome) {
            'defer-evening' => self::isBeforeEveningPushHour() && ! self::isQuietNow()
                ? self::eveningPushOpenToday()
                : self::nextEveningOpen(),
            'defer' => self::nextWindowOpen(),
            default => null, // 'send' — fire as soon as deliverDue picks up
        };

        $newId = (string) Str::uuid();
        TenantContext::runWithout(fn () => SmsMessage::create([
            'id' => $newId,
            'school_id' => $stale->school_id,
            'recipient_name' => $stale->recipient_name,
            'recipient_phone' => $stale->recipient_phone,
            'body' => $stale->body,
            'segments' => Segments::count((string) $stale->body),
            'type' => $type,
            'status' => 'scheduled',
            // 'send' gets scheduled_for = now() and a DeliverDueSms job
            // below ships it straight away. Defer outcomes get their
            // respective wall-clock targets.
            'scheduled_for' => ($when ?? now())->setTimezone('UTC'),
            'related_id' => $stale->related_id,
            'sent_by' => $sentBy,
            'error_message' => null,
            'created_at' => now(),
        ]));

        if ($when === null) {
            DeliverDueSms::dispatch();
        }

        return [
            'ok' => true,
            'id' => $newId,
            'deferred' => $when !== null,
            'when' => $when,
            'whenLabel' => $when ? EthiopianTime::format($when) : null,
        ];
    }

    /**
     * End-of-day rollover. Anything still status='scheduled' with a past
     * scheduled_for at the daily 21:01 sweep didn't drain inside today's
     * send window — bump scheduled_for forward by +24h so an evening-push
     * grade that piled up at 17:00 today retains its evening-of timing
     * tomorrow instead of becoming a 06:00 dawn alert when the morning
     * scheduler wakes up. Same Africa/Addis_Ababa wall-clock, one day
     * later. Idempotent and chunked so a multi-thousand-row backlog
     * doesn't blow the request memory.
     *
     * Returns the number of rows bumped (for the cron's log line).
     */
    /**
     * Rows go to 'pending' just before the gateway call. A worker killed
     * mid-send (deploy, timeout) leaves them pending forever — invisible
     * as failures and counted as sent by the cooldown checks, so a retry
     * skips them. Anything pending longer than any real send takes is
     * marked failed with an "outcome unknown" reason. Returns the count.
     */
    public function failStuckPending(int $minutes = 30): int
    {
        return TenantContext::runWithout(fn () => SmsMessage::query()
            ->where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes($minutes))
            ->where(fn ($q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<', now()->subMinutes($minutes)))
            ->update([
                'status' => 'failed',
                'error_message' => 'sms.error.unknownOutcome',
            ]));
    }

    public function rollOverUndelivered(): int
    {
        $count = 0;
        TenantContext::runWithout(function () use (&$count) {
            SmsMessage::query()
                ->where('status', 'scheduled')
                ->where('scheduled_for', '<=', now())
                ->orderBy('id')
                ->chunkById(500, function ($rows) use (&$count) {
                    foreach ($rows as $row) {
                        // Same wall-clock tomorrow, skipping Sunday — the
                        // rest day holds for carried-over rows too.
                        $next = $row->scheduled_for->copy()->addDay();
                        while ($next->copy()->setTimezone('Africa/Addis_Ababa')->dayOfWeek === UnitValue::SUNDAY) {
                            $next = $next->addDay();
                        }
                        $row->update(['scheduled_for' => $next]);
                        $count++;
                    }
                });
        });

        return $count;
    }

    /**
     * After $succeededSegments billable segments complete for $schoolId,
     * deduct any overage past MONTHLY_SEGMENT_CAP from the school's
     * sms_topup_balance.
     *
     * Everything here is denominated in segments, including the
     * `sms_topup_balance` column: a top-up buys gateway capacity, and
     * capacity is segments. The bundle is still *sold* as "1,000
     * messages" because that is the unit a principal thinks in — see
     * ChapaService::plans(), which credits the segment equivalent.
     *
     * $priorUsed is the monthlyUsed snapshot taken from BillingGate at
     * the top of the originating send call — we treat the new sends as
     * having landed *immediately after* that snapshot, which is true
     * within the lifetime of one HTTP request and good enough for
     * billing. (A second concurrent request could double-deduct in
     * theory; the GREATEST(...,0) floor keeps the column correct.)
     *
     * No-op when the new sends fit entirely inside the free monthly
     * bucket (the common case for any healthy school).
     */
    private function chargeTopupOverage(string $schoolId, int $priorUsed, int $succeededSegments): void
    {
        if ($succeededSegments <= 0) {
            return;
        }

        $cap = BillingGate::MONTHLY_SEGMENT_CAP;
        // How much of the new spend fell inside the free bucket vs past it.
        $monthlyAddition = max(0, min($priorUsed + $succeededSegments, $cap) - min($priorUsed, $cap));
        $topupDeduct = $succeededSegments - $monthlyAddition;
        if ($topupDeduct <= 0) {
            return;
        }

        // Atomic, floored at 0. The broadcast gate refuses overshoots so
        // we shouldn't underflow in normal operation, but a race between
        // two concurrent requests could otherwise; the floor is the cheap
        // safety net.
        //
        // CASE WHEN rather than GREATEST: GREATEST is MySQL-only and this
        // statement runs under SQLite in tests, where it raised
        // "no such function: GREATEST". Same portability rule the billing
        // aggregates already follow.
        DB::table('schools')
            ->where('id', $schoolId)
            ->update([
                'sms_topup_balance' => DB::raw(
                    "CASE WHEN sms_topup_balance - {$topupDeduct} > 0 ".
                    "THEN sms_topup_balance - {$topupDeduct} ELSE 0 END"
                ),
            ]);
    }

    /**
     * Send the same announcement to many recipients, each in their own language.
     *
     * @param  array<int,array{name:string, phone:string, language?:string}>  $recipients
     * @return array{total:int, succeeded:int, failed:int}
     */
    public function broadcast(
        string $schoolId,
        array $recipients,
        string $templateId,
        array $variables,
        ?string $relatedId = null,
        ?string $sentBy = null,
    ): array {
        $variables = $this->withSignature($schoolId, $variables);
        $normalized = collect($recipients)->map(fn ($r) => [
            'name' => $r['name'],
            // Permissive fallback to E.164 for non-canonical shapes — see
            // EthiopianPhone::toLenientE164 docblock.
            'phone' => EthiopianPhone::normalize($r['phone'])
                ?? EthiopianPhone::toLenientE164($r['phone']),
            'language' => $r['language'] ?? 'am',
        ])->filter(fn ($r) => $r['phone'] !== null)->values();

        if ($normalized->isEmpty()) {
            return ['total' => 0, 'succeeded' => 0, 'failed' => 0];
        }

        $type = Templates::meta($templateId)['type'];
        $sender = $this->resolveSender($schoolId);

        // Sender-allocation gate. Refuse the whole batch up-front when
        // no sender is configured — without this, every row would reach
        // the gateway and get refused with a generic rejection, polluting
        // the SMS log with N "refused by provider" rows when the real
        // story is one missing config value.
        if ($sender === null) {
            self::logSenderMissing('broadcast', $schoolId, $normalized->count());
            $reason = __('sms.error.senderNotAllocated');

            return self::bulkLogAndReturn(
                $normalized->map(fn ($r) => [
                    'name' => $r['name'],
                    'phone' => $r['phone'],
                    'body' => Templates::render($templateId, $variables, $r['language']),
                    'relatedId' => $relatedId,
                ]),
                $schoolId, $type, $sentBy, 'failed', $reason,
            );
        }

        // Quiet-hour gate. After-hours bulk sends defer to the next 06:00
        // (same engaging-UX rule the per-recipient send() path uses): each
        // row goes status='scheduled' + scheduled_for, and the deliver-
        // scheduled-sms task drains them when the window opens. Only the
        // small set of same-day-only types (currently absent_alert) skip
        // when the deferral would cross calendar days — announcements,
        // grades, tuition reminders all defer freely.
        if ($quiet = self::quietReason($templateId)) {
            $bodyByLang = [];
            foreach ($normalized as $r) {
                $lang = $r['language'];
                $bodyByLang[$lang] ??= Templates::render($templateId, $variables, $lang);
            }

            // Type-aware target: evening-push types defer to next 17:00,
            // not next 06:00 — keeps the family-together intent across
            // day boundaries for grade/note bulks composed late.
            $when = Templates::isEveningPushType($type)
                ? self::nextEveningOpen()
                : self::nextWindowOpen();
            $crossesDay = Templates::isSameDayOnly($type)
                && $when->toDateString() !== CarbonImmutable::now('Africa/Addis_Ababa')->toDateString();

            $rowStatus = $crossesDay ? 'skipped' : 'scheduled';

            return self::bulkLogAndReturn(
                $normalized->map(fn ($r) => [
                    'name' => $r['name'],
                    'phone' => $r['phone'],
                    'body' => $bodyByLang[$r['language']],
                    'relatedId' => $relatedId,
                ]),
                $schoolId, $type, $sentBy, $rowStatus, $quiet,
                $rowStatus === 'scheduled' ? $when : null,
            );
        }

        // In-window evening-push for bulk paths: a 30-recipient grade
        // batch composed at 11:00 schedules every row for today 17:00.
        // The deliver-scheduled-sms worker drains them when the hour
        // arrives — same atomic-claim path as the after-hours deferral.
        if (Templates::isEveningPushType($type)
            && ! Templates::bypassesQuietHours($templateId)
            && self::isBeforeEveningPushHour()
        ) {
            $bodyByLang = [];
            foreach ($normalized as $r) {
                $lang = $r['language'];
                $bodyByLang[$lang] ??= Templates::render($templateId, $variables, $lang);
            }

            $when = self::eveningPushOpenToday();
            $reason = __('sms.window.eveningPush', ['time' => EthiopianTime::format($when)]);

            return self::bulkLogAndReturn(
                $normalized->map(fn ($r) => [
                    'name' => $r['name'],
                    'phone' => $r['phone'],
                    'body' => $bodyByLang[$r['language']],
                    'relatedId' => $relatedId,
                ]),
                $schoolId, $type, $sentBy, 'scheduled', $reason, $when,
            );
        }

        // Render up-front: the plan gate needs the bodies, because what
        // it has to budget is billed segments and only the rendered text
        // knows how many that is. One render per language, reused below.
        $bodyByLang = [];
        foreach ($normalized as $r) {
            $lang = $r['language'];
            $bodyByLang[$lang] ??= Templates::render($templateId, $variables, $lang);
        }

        // Plan gate — refuse before any gateway calls. Three refusal paths:
        //   1. Plan is already inactive (trial expired, sub lapsed, monthly cap hit)
        //   2. Plan is active but this broadcast would push a TRIAL school
        //      over the trial allowance.
        //   3. Plan is active but this broadcast would push a PAID school
        //      past their monthly bucket. One announcement to 800 parents
        //      from a school near its cap would otherwise blow through it
        //      silently — much better to refuse and surface a top-up CTA.
        //
        // `$needed` is segments, not recipients. A 500-character
        // announcement to 800 parents is 9,600 segments, not 800 units of
        // anything; gating on the recipient count is what let a single
        // click bill more than a month of revenue.
        $plan = BillingGate::status($schoolId);
        $needed = $normalized->sum(fn ($r) => Segments::count($bodyByLang[$r['language']]));

        $trialOvershoot = $plan['plan'] === 'trial'
            && isset($plan['smsUsed'], $plan['smsCap'])
            && (($plan['smsUsed'] + $needed) > $plan['smsCap']);

        // Paid overshoot uses *effectiveRemaining* (monthly bucket + top-up
        // balance), not just the monthly bucket. A school at 4,800/5,000
        // used with a 1,000-credit top-up has 1,200 effective sends left
        // and should be allowed an 800-recipient broadcast.
        $paidOvershoot = $plan['plan'] !== 'trial'
            && $plan['active']
            && isset($plan['effectiveRemaining'])
            && ($needed > $plan['effectiveRemaining']);

        $wouldOvershoot = $trialOvershoot || $paidOvershoot;
        if (! $plan['active'] || $wouldOvershoot) {
            if ($trialOvershoot) {
                $reason = __('sms.gate.broadcastOverCap', [
                    'remaining' => max(0, $plan['smsCap'] - $plan['smsUsed']),
                    'needed' => $needed,
                ]);
            } elseif ($paidOvershoot) {
                // Two reasons effectiveRemaining can be the binding gate:
                // today's hard daily ceiling, or the soft monthly bucket
                // (plus top-up balance). Tell the principal which — the
                // actions they can take are different (wait until tomorrow
                // vs. buy a top-up).
                $dailyBound = isset($plan['dailyRemaining'])
                    && ($plan['dailyRemaining'] <= ($plan['monthlyRemaining'] + $plan['topupBalance']));
                $reason = $dailyBound
                    ? __('sms.gate.broadcastOverDaily', [
                        'remaining' => $plan['dailyRemaining'],
                        'needed' => $needed,
                        'cap' => $plan['dailyCap'] ?? BillingGate::DAILY_SEGMENT_CAP,
                    ])
                    : __('sms.gate.broadcastOverMonthly', [
                        'remaining' => $plan['effectiveRemaining'],
                        'needed' => $needed,
                    ]);
            } else {
                $reason = $plan['reason'] ?? 'Send blocked';
            }

            return self::bulkLogAndReturn(
                $normalized->map(fn ($r) => [
                    'name' => $r['name'],
                    'phone' => $r['phone'],
                    'body' => Templates::render($templateId, $variables, $r['language']),
                    'relatedId' => $relatedId,
                ]),
                $schoolId, $type, $sentBy, 'failed', $reason,
            );
        }

        // Anti-spam: split recipients into "ok to send" and "skip (already
        // capped today)". One batched query (gateCountsBatch) covers all
        // phones at once instead of two queries per recipient — at 800
        // recipients that's 1 query down from 1,600. Per-type cooldown
        // applies to those that have it configured; the daily cap applies
        // to everything except bypass types. Skipped rows are logged so
        // the principal can see "Bekele received the cap on Wednesday —
        // we held back."
        $cooldown = Templates::cooldownMinutesFor($type);
        $bypassCap = Templates::bypassesDailyCap($type);
        $countsByPhone = $this->gateCountsBatch(
            $schoolId,
            $normalized->pluck('phone')->all(),
            $type,
            $cooldown,
        );
        $okRecipients = collect();
        $blockedRows = [];
        foreach ($normalized as $r) {
            $c = $countsByPhone[$r['phone']] ?? ['cooldownHits' => 0, 'dailyCount' => 0];
            $blockReason = null;
            if ($cooldown > 0 && $c['cooldownHits'] > 0) {
                $blockReason = __('sms.gate.cooldown', ['minutes' => $cooldown]);
            } elseif (! $bypassCap && $c['dailyCount'] >= self::RECIPIENT_DAILY_CAP) {
                $blockReason = __('sms.gate.dailyCap', ['cap' => self::RECIPIENT_DAILY_CAP]);
            }
            if ($blockReason !== null) {
                $blockedRows[] = self::newSmsRow(
                    $schoolId, $r['name'], $r['phone'], $bodyByLang[$r['language']],
                    $type, $relatedId, $sentBy,
                ) + ['status' => 'skipped', 'error_message' => $blockReason];

                continue;
            }
            $okRecipients->push($r);
        }
        self::bulkInsert($blockedRows);
        if ($okRecipients->isEmpty()) {
            return ['total' => count($blockedRows), 'succeeded' => 0, 'failed' => count($blockedRows)];
        }

        // Persist all rows up-front as 'pending' so the SMS log shows the
        // attempt before we hit the gateway. `language` is added for our
        // own per-row bookkeeping (the bulk-send loop groups by it) — it
        // isn't a column, so we strip it before the actual insert.
        $rows = $okRecipients->map(fn ($r) => self::newSmsRow(
            $schoolId, $r['name'], $r['phone'], $bodyByLang[$r['language']],
            $type, $relatedId, $sentBy,
        ) + ['status' => 'pending', 'language' => $r['language']])->all();

        self::bulkInsert(array_map(
            fn ($row) => collect($row)->except('language')->all(),
            $rows
        ));

        // ── Bulk send, grouped by language ───────────────────────────────
        // the gateway's bulk_send accepts one body per call. Since all
        // recipients in one language share the same body, we can do at most
        // one bulk call per language (typically just am, sometimes am + en).
        $byLang = [];
        foreach ($rows as $row) {
            $byLang[$row['language']][] = $row;
        }

        $succeeded = 0;
        $failed = 0;
        // Separate tally: $succeeded is messages (what the caller's toast
        // reports), $succeededSegments is what we were billed and what
        // the top-up ledger is denominated in.
        $succeededSegments = 0;

        foreach ($byLang as $lang => $langRows) {
            $phones = array_column($langRows, 'recipient_phone');
            $body = $bodyByLang[$lang];

            // One recipient → /api/send. Two or more → /api/bulk_send.
            // The bulk endpoint misbehaves on single-entry payloads.
            if (count($phones) === 1) {
                $result = $this->gateway->send($phones[0], $body, $sender);
                $providerRef = $result['providerRef'] ?? null;
            } else {
                $campaignName = "temhirt_{$type}_{$lang}_".now()->format('Ymd_His');
                $result = $this->gateway->bulkSendSameBody($phones, $body, $sender, $campaignName);
                $providerRef = $result['campaignId'] ?? null;
            }

            $ids = array_column($langRows, 'id');
            if ($result['success']) {
                SmsMessage::whereIn('id', $ids)->update([
                    'status' => 'sent',  // optimistic — real per-message status arrives via statusCallback
                    'provider_ref' => $providerRef,
                    'sent_at' => now(),
                    // Clear any deferral reason — see the matching
                    // comment in deliverDue().
                    'error_message' => null,
                ]);
                $succeeded += count($langRows);
                // Every row in a language group shares one body, so one
                // segment count covers the group.
                $succeededSegments += count($langRows) * Segments::count($body);
            } else {
                SmsMessage::whereIn('id', $ids)->update([
                    'status' => 'failed',
                    'error_message' => $result['error'] ?? 'unknown error',
                    'provider_error' => $result['providerError'] ?? null,
                ]);
                $failed += count($langRows);
            }
        }

        // Roll the anti-spam-blocked rows into the failed total so the
        // caller's toast accurately reflects "X sent, Y skipped".
        $blocked = count($blockedRows);

        // Charge any overage past the monthly cap to the school's top-up
        // balance. priorUsed is the monthlyUsed snapshot from the gate
        // call at the top of this method — we billed N segments since
        // then, so the helper figures out how many landed past the cap.
        if ($plan['plan'] !== 'trial' && isset($plan['monthlyUsed']) && $succeededSegments > 0) {
            $this->chargeTopupOverage($schoolId, (int) $plan['monthlyUsed'], $succeededSegments);
        }

        return [
            'total' => count($rows) + $blocked,
            'succeeded' => $succeeded,
            'failed' => $failed + $blocked,
        ];
    }

    /**
     * Send a templated SMS to many recipients with per-recipient variables
     * (e.g. childName for absent_alert, tuition_note for tuition_overdue).
     * Mirrors broadcast() — same gates, same logging, same topup billing —
     * but renders one body per recipient and uses the gateway's
     * bulkSendPersonalized endpoint, which accepts {phone, body} pairs in
     * a single HTTP request. Net effect: a 30-recipient batch goes from
     * 30 sequential gateway calls (~6 seconds) to one (~300ms).
     *
     * @param  array<int,array{
     *     name:string, phone:string, language?:string,
     *     vars?:array<string,mixed>, relatedId?:?string
     * }>  $recipients
     * @return array{total:int, succeeded:int, failed:int}
     */
    public function sendPerRecipient(
        string $schoolId,
        array $recipients,
        string $templateId,
        array $sharedVars = [],
        ?string $sentBy = null,
    ): array {
        $sharedVars = $this->withSignature($schoolId, $sharedVars);
        $normalized = collect($recipients)->map(fn ($r) => [
            'name' => $r['name'],
            // Permissive fallback to E.164 for non-canonical shapes — see
            // EthiopianPhone::toLenientE164 docblock.
            'phone' => EthiopianPhone::normalize($r['phone'])
                ?? EthiopianPhone::toLenientE164($r['phone']),
            'language' => $r['language'] ?? 'am',
            'vars' => $r['vars'] ?? [],
            'relatedId' => $r['relatedId'] ?? null,
        ])->filter(fn ($r) => $r['phone'] !== null)->values();

        if ($normalized->isEmpty()) {
            return ['total' => 0, 'succeeded' => 0, 'failed' => 0];
        }

        $type = Templates::meta($templateId)['type'];
        $sender = $this->resolveSender($schoolId);

        // Sender-allocation gate. Refuse the whole batch up-front when
        // no sender is configured — same shape as broadcast() so the
        // SMS log stays consistent across paths.
        if ($sender === null) {
            self::logSenderMissing('sendPerRecipient', $schoolId, $normalized->count());
            $reason = __('sms.error.senderNotAllocated');
            $rendered = $normalized->map(fn ($r) => array_merge($r, [
                'body' => Templates::render(
                    $templateId,
                    array_merge($sharedVars, $r['vars']),
                    $r['language'],
                ),
            ]));

            return self::bulkLogAndReturn(
                $rendered->map(fn ($r) => [
                    'name' => $r['name'],
                    'phone' => $r['phone'],
                    'body' => $r['body'],
                    'relatedId' => $r['relatedId'] ?? null,
                ]),
                $schoolId, $type, $sentBy, 'failed', $reason,
            );
        }

        // Render each recipient's body once, up front. Subsequent gates
        // (quiet-hours, billing, anti-spam) need the body so the SMS log
        // shows what would have been sent — log even on refusal.
        $rendered = $normalized->map(fn ($r) => array_merge($r, [
            'body' => Templates::render(
                $templateId,
                array_merge($sharedVars, $r['vars']),
                $r['language'],
            ),
        ]));

        // Quiet-hour gate — same deferral semantics as broadcast() and
        // the per-recipient send() path. Bulk sends compose their per-
        // recipient bodies up-front, so we already have everything we
        // need to write status='scheduled' rows the deliver-scheduled-
        // sms task can later push through the gateway one-by-one.
        if ($quiet = self::quietReason($templateId)) {
            $when = Templates::isEveningPushType($type)
                ? self::nextEveningOpen()
                : self::nextWindowOpen();
            $crossesDay = Templates::isSameDayOnly($type)
                && $when->toDateString() !== CarbonImmutable::now('Africa/Addis_Ababa')->toDateString();

            $rowStatus = $crossesDay ? 'skipped' : 'scheduled';

            return self::bulkLogAndReturn(
                $rendered, $schoolId, $type, $sentBy, $rowStatus, $quiet,
                $rowStatus === 'scheduled' ? $when : null,
            );
        }

        // In-window evening-push for per-recipient bulks (e.g. grade
        // export to 30 students at 11:00). Each row is scheduled for
        // today's 17:00 so the parent reads it when the kid is home.
        if (Templates::isEveningPushType($type)
            && ! Templates::bypassesQuietHours($templateId)
            && self::isBeforeEveningPushHour()
        ) {
            $when = self::eveningPushOpenToday();
            $reason = __('sms.window.eveningPush', ['time' => EthiopianTime::format($when)]);

            return self::bulkLogAndReturn(
                $rendered, $schoolId, $type, $sentBy, 'scheduled', $reason, $when,
            );
        }

        // Plan gate. Same shape as broadcast(): refuse the whole batch if
        // sending it would overshoot the trial cap, the daily cap, or the
        // paid monthly+topup bucket. Logs each recipient as failed so the
        // SMS log explains why nobody got the message.
        // Segments, not recipients — see the note in broadcast(). Each
        // rendered row carries its own body here, so per-recipient
        // personalisation is priced individually rather than averaged.
        $plan = BillingGate::status($schoolId);
        $needed = Segments::total($rendered->pluck('body'));

        $trialOvershoot = $plan['plan'] === 'trial'
            && isset($plan['smsUsed'], $plan['smsCap'])
            && (($plan['smsUsed'] + $needed) > $plan['smsCap']);

        $paidOvershoot = $plan['plan'] !== 'trial'
            && $plan['active']
            && isset($plan['effectiveRemaining'])
            && ($needed > $plan['effectiveRemaining']);

        if (! $plan['active'] || $trialOvershoot || $paidOvershoot) {
            if ($trialOvershoot) {
                $reason = __('sms.gate.broadcastOverCap', [
                    'remaining' => max(0, $plan['smsCap'] - $plan['smsUsed']),
                    'needed' => $needed,
                ]);
            } elseif ($paidOvershoot) {
                $dailyBound = isset($plan['dailyRemaining'])
                    && ($plan['dailyRemaining'] <= ($plan['monthlyRemaining'] + $plan['topupBalance']));
                $reason = $dailyBound
                    ? __('sms.gate.broadcastOverDaily', [
                        'remaining' => $plan['dailyRemaining'],
                        'needed' => $needed,
                        'cap' => $plan['dailyCap'] ?? BillingGate::DAILY_SEGMENT_CAP,
                    ])
                    : __('sms.gate.broadcastOverMonthly', [
                        'remaining' => $plan['effectiveRemaining'],
                        'needed' => $needed,
                    ]);
            } else {
                $reason = $plan['reason'] ?? 'Send blocked';
            }

            return self::bulkLogAndReturn($rendered, $schoolId, $type, $sentBy, 'failed', $reason);
        }

        // Anti-spam (cooldown + per-recipient daily cap) — one batched
        // query covers every phone in the input.
        $cooldown = Templates::cooldownMinutesFor($type);
        $bypassCap = Templates::bypassesDailyCap($type);
        $countsByPhone = $this->gateCountsBatch(
            $schoolId,
            $rendered->pluck('phone')->all(),
            $type,
            $cooldown,
        );

        $okRecipients = collect();
        $blockedRows = [];
        foreach ($rendered as $r) {
            $c = $countsByPhone[$r['phone']] ?? ['cooldownHits' => 0, 'dailyCount' => 0];
            $blockReason = null;
            if ($cooldown > 0 && $c['cooldownHits'] > 0) {
                $blockReason = __('sms.gate.cooldown', ['minutes' => $cooldown]);
            } elseif (! $bypassCap && $c['dailyCount'] >= self::RECIPIENT_DAILY_CAP) {
                $blockReason = __('sms.gate.dailyCap', ['cap' => self::RECIPIENT_DAILY_CAP]);
            }
            if ($blockReason !== null) {
                $blockedRows[] = self::newSmsRow(
                    $schoolId, $r['name'], $r['phone'], $r['body'],
                    $type, $r['relatedId'], $sentBy,
                ) + ['status' => 'skipped', 'error_message' => $blockReason];

                continue;
            }
            $okRecipients->push($r);
        }
        self::bulkInsert($blockedRows);
        if ($okRecipients->isEmpty()) {
            return [
                'total' => count($blockedRows),
                'succeeded' => 0,
                'failed' => count($blockedRows),
            ];
        }

        // Persist 'pending' rows up-front so the SMS log shows the attempt
        // before the gateway call.
        $pendingRows = $okRecipients->map(fn ($r) => self::newSmsRow(
            $schoolId, $r['name'], $r['phone'], $r['body'],
            $type, $r['relatedId'], $sentBy,
        ) + ['status' => 'pending'])->all();
        self::bulkInsert($pendingRows);
        $pendingIds = array_column($pendingRows, 'id');

        // ── One personalized HTTP call ─────────────────────────────────
        // bulk_send_personalized accepts {phone, body} pairs in a single
        // request. The previous loop fired one /api/send per recipient,
        // serially. For 30 absent students at ~200ms per round-trip that
        // was ~6 seconds; this is one ~300ms call regardless of N.
        $items = array_map(
            fn ($r) => ['phone' => $r['phone'], 'body' => $r['body']],
            $okRecipients->all(),
        );

        $succeeded = 0;
        $failed = 0;

        if (count($items) === 1) {
            // Single-recipient → /api/send (the bulk endpoint misbehaves
            // on single-entry payloads — same constraint as broadcast()).
            $result = $this->gateway->send($items[0]['phone'], $items[0]['body'], $sender);
            $providerRef = $result['providerRef'] ?? null;
        } else {
            $campaign = "temhirt_{$type}_personalized_".now()->format('Ymd_His');
            $result = $this->gateway->bulkSendPersonalized($items, $sender, $campaign);
            $providerRef = $result['campaignId'] ?? null;
        }

        if ($result['success']) {
            SmsMessage::whereIn('id', $pendingIds)->update([
                'status' => 'sent',
                'provider_ref' => $providerRef,
                'sent_at' => now(),
                // Same hygiene as deliverDue + broadcast — clear any
                // earlier deferral reason so a successful send doesn't
                // carry stale "Held until 17:00…" residue.
                'error_message' => null,
            ]);
            $succeeded = count($pendingIds);
            // Personalised sends each carry their own body, so the billed
            // total has to be summed per row rather than multiplied out.
            $succeededSegments = Segments::total(array_column($items, 'body'));
        } else {
            SmsMessage::whereIn('id', $pendingIds)->update([
                'status' => 'failed',
                'error_message' => $result['error'] ?? 'unknown error',
                'provider_error' => $result['providerError'] ?? null,
            ]);
            $failed = count($pendingIds);
            $succeededSegments = 0;
        }

        if ($plan['plan'] !== 'trial' && isset($plan['monthlyUsed']) && $succeededSegments > 0) {
            $this->chargeTopupOverage($schoolId, (int) $plan['monthlyUsed'], $succeededSegments);
        }

        $blocked = count($blockedRows);

        return [
            'total' => count($pendingRows) + $blocked,
            'succeeded' => $succeeded,
            'failed' => $failed + $blocked,
        ];
    }
}

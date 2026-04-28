<?php

namespace App\Services;

use App\Models\School;
use App\Models\SmsMessage;
use App\Services\Sms\SmsGateway;
use App\Sms\Templates;
use App\Support\EthiopianPhone;
use Carbon\CarbonImmutable;
use Carbon\Constants\UnitValue;
use Illuminate\Support\Facades\DB;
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
     * Templates that bypass quiet hours entirely. Auth flows (phone OTP at
     * signup, password reset code) cannot wait for office hours — a
     * principal who clicks "verify phone" at 9 PM Sunday still needs the
     * code immediately, otherwise the signup funnel breaks.
     *
     * Listed by template ID rather than `type` because both phone_otp
     * and password_reset share the generic 'custom' type with billing
     * reminders, which we DO want to honour quiet hours for.
     */
    private const QUIET_HOURS_BYPASS_TEMPLATES = ['phone_otp', 'password_reset'];

    /**
     * Quiet-hour gate. Returns a reason string when sending is disallowed,
     * or null when it's fine. Two stacked rules:
     *
     *   1. Sunday — schools are closed, parents shouldn't get absence
     *      pings on their day off. Hard block regardless of time.
     *   2. Daily window — outside [SMS_SEND_START_TIME, SMS_SEND_END_TIME)
     *      Africa/Addis_Ababa, the gateway is paused. Defaults to the
     *      6:00–17:30 work day; configure via .env.
     *
     * Critical auth templates (phone_otp, password_reset) bypass both
     * rules — see QUIET_HOURS_BYPASS_TEMPLATES.
     *
     * @param  ?string  $templateId  Pass the template id where known so
     *                               auth flows can bypass quiet hours.
     */
    public static function quietReason(?string $templateId = null): ?string
    {
        if ($templateId !== null
            && in_array($templateId, self::QUIET_HOURS_BYPASS_TEMPLATES, true)) {
            return null;
        }

        $now = CarbonImmutable::now('Africa/Addis_Ababa');
        if ($now->dayOfWeek === UnitValue::SUNDAY) {
            return __('sms.quiet.sunday');
        }

        $start = (string) config('services.sms.send_window_start', '06:00');
        $end = (string) config('services.sms.send_window_end', '17:30');
        $nowHm = $now->format('H:i');
        // Lexicographic compare on "HH:MM" matches numeric ordering.
        if ($nowHm < $start || $nowHm >= $end) {
            return __('sms.quiet.afterHours', ['start' => $start, 'end' => $end]);
        }

        return null;
    }

    /**
     * Type-specific quiet rule: attendance SMS only goes out before noon.
     * After 12:00 the school day is more than half over and "absent today"
     * notifications start to feel like nagging — parents already know by
     * then. Welcome SMS for new students stays time-of-day-unrestricted.
     */
    public static function quietReasonForType(string $type, ?string $templateId = null): ?string
    {
        if ($r = self::quietReason($templateId)) {
            return $r;
        }
        if ($type === 'absent') {
            $now = CarbonImmutable::now('Africa/Addis_Ababa');
            if ($now->hour >= 12) {
                return __('sms.quiet.afternoon');
            }
        }

        return null;
    }

    /** Convenience boolean for views/controllers. */
    public static function isQuietNow(): bool
    {
        return self::quietReason() !== null;
    }

    /**
     * Anti-spam: how recently a parent already received the same TYPE of
     * SMS before we treat a fresh send as a duplicate. Zero means no
     * dedupe — used for types where multiple sends in a short window are
     * legitimate (announcements are batches, grades are per entry,
     * absences are one-per-day-anyway).
     *
     *   - note (free-text): 5 min — anti-double-click; teachers can still
     *     correct themselves but can't accidentally send a note 6 times.
     *   - fee  (tuition):   24h — once a day is plenty for a reminder; a
     *     principal mashing the bulk button shouldn't blast a parent at
     *     8:00, 8:01, 8:02.
     */
    public static function dedupeMinutesFor(string $type): int
    {
        return match ($type) {
            'note' => 5,
            'fee' => 60 * 24,
            default => 0,
        };
    }

    /**
     * Per-recipient daily cap. No matter the template, we won't push more
     * than this many SMS to the same phone in a 24h rolling window from
     * the same school. Sized so a normal day (1 absence + 2 grades +
     * 1 announcement = 4) sits well under the cap, but a runaway
     * principal-side click loop can't exhaust the family's SMS patience.
     *
     * Bypassed for types where the message is unique by definition or
     * critical: welcome (one-time), phone_otp (auth), custom (billing
     * reminders to the principal — they're the school's own contact).
     */
    public const RECIPIENT_DAILY_CAP = 8;

    private static function bypassesDailyCap(string $type): bool
    {
        return in_array($type, ['welcome', 'phone_otp', 'custom'], true);
    }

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
     * Send one SMS using a template.
     *
     * @return array{id:string, ok:bool, error?:string}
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
        $phone = EthiopianPhone::normalize($recipientPhone);
        if (! $phone) {
            return ['id' => '', 'ok' => false, 'error' => 'Invalid phone number'];
        }

        $body = Templates::render($templateId, $variables, $language);
        $smsId = (string) Str::uuid();
        $type = Templates::meta($templateId)['type'];
        $sender = $this->school($schoolId)?->effectiveSmsSender();

        // Quiet-hour gate. Sunday for everything, plus the noon-attendance
        // rule. Logged with status='skipped' (not failed) — this isn't a
        // gateway error, it's a policy refusal to bother parents on the
        // school's own quiet day. We deliberately don't queue for Monday:
        // a message decided on Sunday afternoon may be wrong by Monday
        // (the parent might have paid, the kid might have transferred),
        // and the audit trail is cleaner when each row reflects exactly
        // one human decision.
        if ($quiet = self::quietReasonForType($type, $templateId)) {
            SmsMessage::create([
                'id' => $smsId,
                'school_id' => $schoolId,
                'recipient_name' => $recipientName,
                'recipient_phone' => $phone,
                'body' => $body,
                'type' => $type,
                'status' => 'skipped',
                'error_message' => $quiet,
                'related_id' => $relatedId,
                'sent_by' => $sentBy,
            ]);

            return ['id' => $smsId, 'ok' => false, 'error' => $quiet];
        }

        // Anti-spam gates: per-type cooldown + per-recipient daily cap.
        // Both counters come from one combined query (gateCounts) instead
        // of the previous EXISTS + COUNT pair. Same `skipped` status
        // semantics as the quiet-hour gate — we held it back on purpose,
        // the gateway never saw the request.
        $cooldown = self::dedupeMinutesFor($type);
        $counts = $this->gateCounts($schoolId, $phone, $type, $cooldown);

        if ($cooldown > 0 && $counts['cooldownHits'] > 0) {
            $reason = __('sms.gate.cooldown', ['minutes' => $cooldown]);
            SmsMessage::create([
                'id' => $smsId,
                'school_id' => $schoolId,
                'recipient_name' => $recipientName,
                'recipient_phone' => $phone,
                'body' => $body,
                'type' => $type,
                'status' => 'skipped',
                'error_message' => $reason,
                'related_id' => $relatedId,
                'sent_by' => $sentBy,
            ]);

            return ['id' => $smsId, 'ok' => false, 'error' => $reason];
        }

        if (! self::bypassesDailyCap($type)
            && $counts['dailyCount'] >= self::RECIPIENT_DAILY_CAP) {
            $reason = __('sms.gate.dailyCap', ['cap' => self::RECIPIENT_DAILY_CAP]);
            SmsMessage::create([
                'id' => $smsId,
                'school_id' => $schoolId,
                'recipient_name' => $recipientName,
                'recipient_phone' => $phone,
                'body' => $body,
                'type' => $type,
                'status' => 'skipped',
                'error_message' => $reason,
                'related_id' => $relatedId,
                'sent_by' => $sentBy,
            ]);

            return ['id' => $smsId, 'ok' => false, 'error' => $reason];
        }

        // Billing gate — refuse to call gateway if plan inactive.
        $plan = BillingGate::status($schoolId);
        if (! $plan['active']) {
            SmsMessage::create([
                'id' => $smsId,
                'school_id' => $schoolId,
                'recipient_name' => $recipientName,
                'recipient_phone' => $phone,
                'body' => $body,
                'type' => $type,
                'status' => 'failed',
                'error_message' => $plan['reason'],
                'related_id' => $relatedId,
                'sent_by' => $sentBy,
            ]);

            return ['id' => $smsId, 'ok' => false, 'error' => $plan['reason']];
        }

        SmsMessage::create([
            'id' => $smsId,
            'school_id' => $schoolId,
            'recipient_name' => $recipientName,
            'recipient_phone' => $phone,
            'body' => $body,
            'type' => $type,
            'status' => 'pending',
            'related_id' => $relatedId,
            'sent_by' => $sentBy,
        ]);

        $result = $this->gateway->send($phone, $body, $sender);

        SmsMessage::where('id', $smsId)->update([
            'status' => $result['success'] ? 'sent' : 'failed',
            'provider_ref' => $result['providerRef'] ?? null,
            'error_message' => $result['error'] ?? null,
            'sent_at' => $result['success'] ? now() : null,
        ]);

        // If this single send landed past the monthly cap, deduct one
        // credit from the top-up balance. Only paid plans have a topup
        // ledger — trial sends never touch this path.
        if ($result['success']
            && ($plan['plan'] ?? null) !== 'trial'
            && isset($plan['monthlyUsed'])) {
            $this->chargeTopupOverage($schoolId, (int) $plan['monthlyUsed'], 1);
        }

        return ['id' => $smsId, 'ok' => $result['success'], 'error' => $result['error'] ?? null];
    }

    /**
     * After $succeeded billable sends complete for $schoolId, deduct any
     * overage past MONTHLY_SMS_CAP from the school's sms_topup_balance.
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
    private function chargeTopupOverage(string $schoolId, int $priorUsed, int $succeeded): void
    {
        if ($succeeded <= 0) {
            return;
        }

        $cap = BillingGate::MONTHLY_SMS_CAP;
        // How many of the new sends fell inside the free bucket vs past it.
        $monthlyAddition = max(0, min($priorUsed + $succeeded, $cap) - min($priorUsed, $cap));
        $topupDeduct = $succeeded - $monthlyAddition;
        if ($topupDeduct <= 0) {
            return;
        }

        // Atomic, floored at 0. The broadcast gate refuses overshoots so
        // we shouldn't underflow in normal operation, but a race between
        // two concurrent requests could otherwise; GREATEST is the cheap
        // safety net.
        DB::table('schools')
            ->where('id', $schoolId)
            ->update([
                'sms_topup_balance' => DB::raw(
                    "GREATEST(sms_topup_balance - {$topupDeduct}, 0)"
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
        $normalized = collect($recipients)->map(fn ($r) => [
            'name' => $r['name'],
            'phone' => EthiopianPhone::normalize($r['phone']),
            'language' => $r['language'] ?? 'am',
        ])->filter(fn ($r) => $r['phone'] !== null)->values();

        if ($normalized->isEmpty()) {
            return ['total' => 0, 'succeeded' => 0, 'failed' => 0];
        }

        $type = Templates::meta($templateId)['type'];
        $sender = $this->school($schoolId)?->effectiveSmsSender();

        // Quiet-hour gate (Sunday + outside the daily send window in
        // Africa/Addis_Ababa). Same shape as the billing gate — bulk-write
        // `skipped` rows so the SMS log shows the attempt and the reason.
        if ($quiet = self::quietReason($templateId)) {
            $bodyByLang = [];
            foreach ($normalized as $r) {
                $lang = $r['language'];
                $bodyByLang[$lang] ??= Templates::render($templateId, $variables, $lang);
            }
            $rows = $normalized->map(fn ($r) => [
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'recipient_name' => $r['name'],
                'recipient_phone' => $r['phone'],
                'body' => $bodyByLang[$r['language']],
                'type' => $type,
                'status' => 'skipped',
                'error_message' => $quiet,
                'related_id' => $relatedId,
                'sent_by' => $sentBy,
                'created_at' => now(),
            ])->all();
            SmsMessage::insert($rows);

            return ['total' => count($rows), 'succeeded' => 0, 'failed' => count($rows)];
        }

        // Plan gate — refuse before any gateway calls. Three refusal paths:
        //   1. Plan is already inactive (trial expired, sub lapsed, monthly cap hit)
        //   2. Plan is active but this broadcast would push a TRIAL school
        //      over the trial SMS cap. Without #2, a school at 250/300 used
        //      could broadcast to 200 parents and end the day at 450 used.
        //   3. Plan is active but this broadcast would push a PAID school
        //      past their monthly bucket. One announcement to 800 parents
        //      from a school at 4,400/5,000 used would otherwise blow the
        //      cap silently — much better to refuse and surface a top-up CTA.
        $plan = BillingGate::status($schoolId);
        $needed = $normalized->count();

        $trialOvershoot = ($plan['plan'] ?? null) === 'trial'
            && isset($plan['smsUsed'], $plan['smsCap'])
            && (($plan['smsUsed'] + $needed) > $plan['smsCap']);

        // Paid overshoot uses *effectiveRemaining* (monthly bucket + top-up
        // balance), not just the monthly bucket. A school at 4,800/5,000
        // used with a 1,000-credit top-up has 1,200 effective sends left
        // and should be allowed an 800-recipient broadcast.
        $paidOvershoot = ($plan['plan'] ?? null) !== 'trial'
            && ($plan['active'] ?? false)
            && isset($plan['effectiveRemaining'])
            && ($needed > $plan['effectiveRemaining']);

        $wouldOvershoot = $trialOvershoot || $paidOvershoot;
        if (! $plan['active'] || $wouldOvershoot) {
            if ($trialOvershoot) {
                $reason = __('sms.gate.broadcastOverCap', [
                    'remaining' => max(0, ($plan['smsCap'] ?? 0) - ($plan['smsUsed'] ?? 0)),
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
                        'cap' => $plan['dailyCap'] ?? BillingGate::DAILY_SMS_CAP,
                    ])
                    : __('sms.gate.broadcastOverMonthly', [
                        'remaining' => $plan['effectiveRemaining'],
                        'needed' => $needed,
                    ]);
            } else {
                $reason = $plan['reason'] ?? 'Send blocked';
            }
            $rows = $normalized->map(fn ($r) => [
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'recipient_name' => $r['name'],
                'recipient_phone' => $r['phone'],
                'body' => Templates::render($templateId, $variables, $r['language']),
                'type' => $type,
                'status' => 'failed',
                'error_message' => $reason,
                'related_id' => $relatedId,
                'sent_by' => $sentBy,
                'created_at' => now(),
            ])->all();
            SmsMessage::insert($rows);

            return ['total' => count($rows), 'succeeded' => 0, 'failed' => count($rows)];
        }

        $bodyByLang = [];
        foreach ($normalized as $r) {
            $lang = $r['language'];
            $bodyByLang[$lang] ??= Templates::render($templateId, $variables, $lang);
        }

        // Anti-spam: split recipients into "ok to send" and "skip (already
        // capped today)". One batched query (gateCountsBatch) covers all
        // phones at once instead of two queries per recipient — at 800
        // recipients that's 1 query down from 1,600. Per-type cooldown
        // applies to those that have it configured; the daily cap applies
        // to everything except bypass types. Skipped rows are logged so
        // the principal can see "Bekele received the cap on Wednesday —
        // we held back."
        $cooldown = self::dedupeMinutesFor($type);
        $bypassCap = self::bypassesDailyCap($type);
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
                $blockedRows[] = [
                    'id' => (string) Str::uuid(),
                    'school_id' => $schoolId,
                    'recipient_name' => $r['name'],
                    'recipient_phone' => $r['phone'],
                    'body' => $bodyByLang[$r['language']],
                    'type' => $type,
                    'status' => 'skipped',
                    'error_message' => $blockReason,
                    'related_id' => $relatedId,
                    'sent_by' => $sentBy,
                    'created_at' => now(),
                ];

                continue;
            }
            $okRecipients->push($r);
        }
        if (! empty($blockedRows)) {
            SmsMessage::insert($blockedRows);
        }
        if ($okRecipients->isEmpty()) {
            return ['total' => count($blockedRows), 'succeeded' => 0, 'failed' => count($blockedRows)];
        }

        // Persist all rows up-front as 'pending' so the SMS log shows the
        // attempt before we hit the gateway.
        $rows = $okRecipients->map(fn ($r) => [
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'recipient_name' => $r['name'],
            'recipient_phone' => $r['phone'],
            'body' => $bodyByLang[$r['language']],
            'language' => $r['language'],
            'type' => $type,
            'status' => 'pending',
            'related_id' => $relatedId,
            'sent_by' => $sentBy,
            'created_at' => now(),
        ])->all();

        // The `language` key is for our in-process bookkeeping — strip before insert.
        SmsMessage::insert(array_map(
            fn ($row) => collect($row)->except('language')->all(),
            $rows
        ));

        // ── Bulk send, grouped by language ───────────────────────────────
        // AfroMessage's bulk_send accepts one body per call. Since all
        // recipients in one language share the same body, we can do at most
        // one bulk call per language (typically just am, sometimes am + en).
        $byLang = [];
        foreach ($rows as $row) {
            $byLang[$row['language']][] = $row;
        }

        $succeeded = 0;
        $failed = 0;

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
                ]);
                $succeeded += count($langRows);
            } else {
                SmsMessage::whereIn('id', $ids)->update([
                    'status' => 'failed',
                    'error_message' => $result['error'] ?? 'unknown error',
                ]);
                $failed += count($langRows);
            }
        }

        // Roll the anti-spam-blocked rows into the failed total so the
        // caller's toast accurately reflects "X sent, Y skipped".
        $blocked = count($blockedRows);

        // Charge any overage past the monthly cap to the school's top-up
        // balance. priorUsed is the monthlyUsed snapshot from the gate
        // call at the top of this method — we billed N successful sends
        // since then, so the helper figures out how many of those landed
        // past the cap.
        if (($plan['plan'] ?? null) !== 'trial' && isset($plan['monthlyUsed']) && $succeeded > 0) {
            $this->chargeTopupOverage($schoolId, (int) $plan['monthlyUsed'], $succeeded);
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
        $normalized = collect($recipients)->map(fn ($r) => [
            'name' => $r['name'],
            'phone' => EthiopianPhone::normalize($r['phone']),
            'language' => $r['language'] ?? 'am',
            'vars' => $r['vars'] ?? [],
            'relatedId' => $r['relatedId'] ?? null,
        ])->filter(fn ($r) => $r['phone'] !== null)->values();

        if ($normalized->isEmpty()) {
            return ['total' => 0, 'succeeded' => 0, 'failed' => 0];
        }

        $type = Templates::meta($templateId)['type'];
        $sender = $this->school($schoolId)?->effectiveSmsSender();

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

        // Quiet-hour gate (Sunday + outside the daily send window in
        // Africa/Addis_Ababa).
        if ($quiet = self::quietReason($templateId)) {
            $rows = $rendered->map(fn ($r) => [
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'recipient_name' => $r['name'],
                'recipient_phone' => $r['phone'],
                'body' => $r['body'],
                'type' => $type,
                'status' => 'skipped',
                'error_message' => $quiet,
                'related_id' => $r['relatedId'],
                'sent_by' => $sentBy,
                'created_at' => now(),
            ])->all();
            SmsMessage::insert($rows);

            return ['total' => count($rows), 'succeeded' => 0, 'failed' => count($rows)];
        }

        // Plan gate. Same shape as broadcast(): refuse the whole batch if
        // sending it would overshoot the trial cap, the daily cap, or the
        // paid monthly+topup bucket. Logs each recipient as failed so the
        // SMS log explains why nobody got the message.
        $plan = BillingGate::status($schoolId);
        $needed = $rendered->count();

        $trialOvershoot = ($plan['plan'] ?? null) === 'trial'
            && isset($plan['smsUsed'], $plan['smsCap'])
            && (($plan['smsUsed'] + $needed) > $plan['smsCap']);

        $paidOvershoot = ($plan['plan'] ?? null) !== 'trial'
            && ($plan['active'] ?? false)
            && isset($plan['effectiveRemaining'])
            && ($needed > $plan['effectiveRemaining']);

        if (! $plan['active'] || $trialOvershoot || $paidOvershoot) {
            if ($trialOvershoot) {
                $reason = __('sms.gate.broadcastOverCap', [
                    'remaining' => max(0, ($plan['smsCap'] ?? 0) - ($plan['smsUsed'] ?? 0)),
                    'needed' => $needed,
                ]);
            } elseif ($paidOvershoot) {
                $dailyBound = isset($plan['dailyRemaining'])
                    && ($plan['dailyRemaining'] <= ($plan['monthlyRemaining'] + $plan['topupBalance']));
                $reason = $dailyBound
                    ? __('sms.gate.broadcastOverDaily', [
                        'remaining' => $plan['dailyRemaining'],
                        'needed' => $needed,
                        'cap' => $plan['dailyCap'] ?? BillingGate::DAILY_SMS_CAP,
                    ])
                    : __('sms.gate.broadcastOverMonthly', [
                        'remaining' => $plan['effectiveRemaining'],
                        'needed' => $needed,
                    ]);
            } else {
                $reason = $plan['reason'] ?? 'Send blocked';
            }
            $rows = $rendered->map(fn ($r) => [
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'recipient_name' => $r['name'],
                'recipient_phone' => $r['phone'],
                'body' => $r['body'],
                'type' => $type,
                'status' => 'failed',
                'error_message' => $reason,
                'related_id' => $r['relatedId'],
                'sent_by' => $sentBy,
                'created_at' => now(),
            ])->all();
            SmsMessage::insert($rows);

            return ['total' => count($rows), 'succeeded' => 0, 'failed' => count($rows)];
        }

        // Anti-spam (cooldown + per-recipient daily cap) — one batched
        // query covers every phone in the input.
        $cooldown = self::dedupeMinutesFor($type);
        $bypassCap = self::bypassesDailyCap($type);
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
                $blockedRows[] = [
                    'id' => (string) Str::uuid(),
                    'school_id' => $schoolId,
                    'recipient_name' => $r['name'],
                    'recipient_phone' => $r['phone'],
                    'body' => $r['body'],
                    'type' => $type,
                    'status' => 'skipped',
                    'error_message' => $blockReason,
                    'related_id' => $r['relatedId'],
                    'sent_by' => $sentBy,
                    'created_at' => now(),
                ];

                continue;
            }
            $okRecipients->push($r);
        }
        if (! empty($blockedRows)) {
            SmsMessage::insert($blockedRows);
        }
        if ($okRecipients->isEmpty()) {
            return [
                'total' => count($blockedRows),
                'succeeded' => 0,
                'failed' => count($blockedRows),
            ];
        }

        // Persist 'pending' rows up-front so the SMS log shows the attempt
        // before the gateway call.
        $pendingRows = $okRecipients->map(fn ($r) => [
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'recipient_name' => $r['name'],
            'recipient_phone' => $r['phone'],
            'body' => $r['body'],
            'type' => $type,
            'status' => 'pending',
            'related_id' => $r['relatedId'],
            'sent_by' => $sentBy,
            'created_at' => now(),
        ])->all();
        SmsMessage::insert($pendingRows);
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
            ]);
            $succeeded = count($pendingIds);
        } else {
            SmsMessage::whereIn('id', $pendingIds)->update([
                'status' => 'failed',
                'error_message' => $result['error'] ?? 'unknown error',
            ]);
            $failed = count($pendingIds);
        }

        if (($plan['plan'] ?? null) !== 'trial' && isset($plan['monthlyUsed']) && $succeeded > 0) {
            $this->chargeTopupOverage($schoolId, (int) $plan['monthlyUsed'], $succeeded);
        }

        $blocked = count($blockedRows);

        return [
            'total' => count($pendingRows) + $blocked,
            'succeeded' => $succeeded,
            'failed' => $failed + $blocked,
        ];
    }
}

<?php

namespace App\Services;

use App\Models\School;
use App\Models\SmsMessage;
use App\Services\Sms\SmsGateway;
use App\Sms\Templates;
use App\Support\EthiopianPhone;
use Carbon\CarbonImmutable;
use Carbon\Constants\UnitValue;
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
     * @var array<string, ?\App\Models\School>
     */
    private array $schoolCache = [];

    public function __construct(private readonly SmsGateway $gateway) {}

    private function school(string $schoolId): ?School
    {
        return $this->schoolCache[$schoolId] ??= School::find($schoolId);
    }

    /**
     * Quiet-hour gate: SMS is paused on Sundays (school closed). Returns a
     * reason string when sending is disallowed, or null when it's fine.
     * Anchored to Africa/Addis_Ababa so it ignores the server's tz config.
     */
    public static function quietReason(): ?string
    {
        $now = CarbonImmutable::now('Africa/Addis_Ababa');
        if ($now->dayOfWeek === UnitValue::SUNDAY) {
            return __('sms.quiet.sunday');
        }
        return null;
    }

    /**
     * Type-specific quiet rule: attendance SMS only goes out before noon.
     * After 12:00 the school day is more than half over and "absent today"
     * notifications start to feel like nagging — parents already know by
     * then. Welcome SMS for new students stays time-of-day-unrestricted.
     */
    public static function quietReasonForType(string $type): ?string
    {
        if ($r = self::quietReason()) return $r;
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
            'fee'  => 60 * 24,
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

    private function recentlySentSameType(string $schoolId, string $phone, string $type, int $minutes): bool
    {
        if ($minutes <= 0) return false;
        return SmsMessage::where('school_id', $schoolId)
            ->where('recipient_phone', $phone)
            ->where('type', $type)
            ->whereIn('status', ['sent', 'pending', 'delivered'])
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }

    private function dailyCountTo(string $schoolId, string $phone): int
    {
        return SmsMessage::where('school_id', $schoolId)
            ->where('recipient_phone', $phone)
            ->whereIn('status', ['sent', 'pending', 'delivered'])
            ->where('created_at', '>=', now()->subDay())
            ->count();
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
        array  $variables,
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
        $type  = Templates::meta($templateId)['type'];
        $sender = $this->school($schoolId)?->effectiveSmsSender();

        // Quiet-hour gate. Sunday for everything, plus the noon-attendance
        // rule. Logged with status='skipped' (not failed) — this isn't a
        // gateway error, it's a policy refusal to bother parents on the
        // school's own quiet day. We deliberately don't queue for Monday:
        // a message decided on Sunday afternoon may be wrong by Monday
        // (the parent might have paid, the kid might have transferred),
        // and the audit trail is cleaner when each row reflects exactly
        // one human decision.
        if ($quiet = self::quietReasonForType($type)) {
            SmsMessage::create([
                'id'              => $smsId,
                'school_id'       => $schoolId,
                'recipient_name'  => $recipientName,
                'recipient_phone' => $phone,
                'body'            => $body,
                'type'            => $type,
                'status'          => 'skipped',
                'error_message'   => $quiet,
                'related_id'      => $relatedId,
                'sent_by'         => $sentBy,
            ]);
            return ['id' => $smsId, 'ok' => false, 'error' => $quiet];
        }

        // Anti-spam: per-type cooldown to the same parent. Same status
        // semantics as the quiet-hour skip — `skipped`, not `failed`. The
        // gateway never saw the request; we held it back on purpose.
        $cooldown = self::dedupeMinutesFor($type);
        if ($this->recentlySentSameType($schoolId, $phone, $type, $cooldown)) {
            $reason = __('sms.gate.cooldown', ['minutes' => $cooldown]);
            SmsMessage::create([
                'id'              => $smsId,
                'school_id'       => $schoolId,
                'recipient_name'  => $recipientName,
                'recipient_phone' => $phone,
                'body'            => $body,
                'type'            => $type,
                'status'          => 'skipped',
                'error_message'   => $reason,
                'related_id'      => $relatedId,
                'sent_by'         => $sentBy,
            ]);
            return ['id' => $smsId, 'ok' => false, 'error' => $reason];
        }

        // Anti-spam: per-recipient daily cap. Bypassed for one-time and
        // auth flows (welcome, phone_otp, custom).
        if (! self::bypassesDailyCap($type)
            && $this->dailyCountTo($schoolId, $phone) >= self::RECIPIENT_DAILY_CAP) {
            $reason = __('sms.gate.dailyCap', ['cap' => self::RECIPIENT_DAILY_CAP]);
            SmsMessage::create([
                'id'              => $smsId,
                'school_id'       => $schoolId,
                'recipient_name'  => $recipientName,
                'recipient_phone' => $phone,
                'body'            => $body,
                'type'            => $type,
                'status'          => 'skipped',
                'error_message'   => $reason,
                'related_id'      => $relatedId,
                'sent_by'         => $sentBy,
            ]);
            return ['id' => $smsId, 'ok' => false, 'error' => $reason];
        }

        // Billing gate — refuse to call gateway if plan inactive.
        $plan = BillingGate::status($schoolId);
        if (! $plan['active']) {
            SmsMessage::create([
                'id'              => $smsId,
                'school_id'       => $schoolId,
                'recipient_name'  => $recipientName,
                'recipient_phone' => $phone,
                'body'            => $body,
                'type'            => $type,
                'status'          => 'failed',
                'error_message'   => $plan['reason'],
                'related_id'      => $relatedId,
                'sent_by'         => $sentBy,
            ]);
            return ['id' => $smsId, 'ok' => false, 'error' => $plan['reason']];
        }

        SmsMessage::create([
            'id'              => $smsId,
            'school_id'       => $schoolId,
            'recipient_name'  => $recipientName,
            'recipient_phone' => $phone,
            'body'            => $body,
            'type'            => $type,
            'status'          => 'pending',
            'related_id'      => $relatedId,
            'sent_by'         => $sentBy,
        ]);

        $result = $this->gateway->send($phone, $body, $sender);

        SmsMessage::where('id', $smsId)->update([
            'status'        => $result['success'] ? 'sent' : 'failed',
            'provider_ref'  => $result['providerRef'] ?? null,
            'error_message' => $result['error'] ?? null,
            'sent_at'       => $result['success'] ? now() : null,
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
        if ($succeeded <= 0) return;

        $cap = BillingGate::MONTHLY_SMS_CAP;
        // How many of the new sends fell inside the free bucket vs past it.
        $monthlyAddition = max(0, min($priorUsed + $succeeded, $cap) - min($priorUsed, $cap));
        $topupDeduct     = $succeeded - $monthlyAddition;
        if ($topupDeduct <= 0) return;

        // Atomic, floored at 0. The broadcast gate refuses overshoots so
        // we shouldn't underflow in normal operation, but a race between
        // two concurrent requests could otherwise; GREATEST is the cheap
        // safety net.
        \Illuminate\Support\Facades\DB::table('schools')
            ->where('id', $schoolId)
            ->update([
                'sms_topup_balance' => \Illuminate\Support\Facades\DB::raw(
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
        array  $recipients,
        string $templateId,
        array  $variables,
        ?string $relatedId = null,
        ?string $sentBy = null,
    ): array {
        $normalized = collect($recipients)->map(fn ($r) => [
            'name'     => $r['name'],
            'phone'    => EthiopianPhone::normalize($r['phone']),
            'language' => $r['language'] ?? 'am',
        ])->filter(fn ($r) => $r['phone'] !== null)->values();

        if ($normalized->isEmpty()) {
            return ['total' => 0, 'succeeded' => 0, 'failed' => 0];
        }

        $type = Templates::meta($templateId)['type'];
        $sender = $this->school($schoolId)?->effectiveSmsSender();

        // Quiet-hour gate (Sunday in Africa/Addis_Ababa). Same shape as the
        // billing gate — bulk-write `failed` rows so the SMS log shows the
        // attempt and the reason.
        if ($quiet = self::quietReason()) {
            $bodyByLang = [];
            foreach ($normalized as $r) {
                $lang = $r['language'];
                $bodyByLang[$lang] ??= Templates::render($templateId, $variables, $lang);
            }
            $rows = $normalized->map(fn ($r) => [
                'id'              => (string) Str::uuid(),
                'school_id'       => $schoolId,
                'recipient_name'  => $r['name'],
                'recipient_phone' => $r['phone'],
                'body'            => $bodyByLang[$r['language']],
                'type'            => $type,
                'status'          => 'skipped',
                'error_message'   => $quiet,
                'related_id'      => $relatedId,
                'sent_by'         => $sentBy,
                'created_at'      => now(),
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
                    'needed'    => $needed,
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
                        'needed'    => $needed,
                        'cap'       => $plan['dailyCap'] ?? BillingGate::DAILY_SMS_CAP,
                    ])
                    : __('sms.gate.broadcastOverMonthly', [
                        'remaining' => $plan['effectiveRemaining'],
                        'needed'    => $needed,
                    ]);
            } else {
                $reason = $plan['reason'] ?? 'Send blocked';
            }
            $rows = $normalized->map(fn ($r) => [
                'id'              => (string) Str::uuid(),
                'school_id'       => $schoolId,
                'recipient_name'  => $r['name'],
                'recipient_phone' => $r['phone'],
                'body'            => Templates::render($templateId, $variables, $r['language']),
                'type'            => $type,
                'status'          => 'failed',
                'error_message'   => $reason,
                'related_id'      => $relatedId,
                'sent_by'         => $sentBy,
                'created_at'      => now(),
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
        // capped today)". Per-type cooldown applies to those that have it
        // configured; the daily cap applies to everything except bypass
        // types. Skipped rows are logged as failed so the principal can
        // see "Bekele received the cap on Wednesday — we held back."
        $cooldown = self::dedupeMinutesFor($type);
        $bypassCap = self::bypassesDailyCap($type);
        $okRecipients = collect();
        $blockedRows  = [];
        foreach ($normalized as $r) {
            $blockReason = null;
            if ($cooldown > 0 && $this->recentlySentSameType($schoolId, $r['phone'], $type, $cooldown)) {
                $blockReason = __('sms.gate.cooldown', ['minutes' => $cooldown]);
            } elseif (! $bypassCap && $this->dailyCountTo($schoolId, $r['phone']) >= self::RECIPIENT_DAILY_CAP) {
                $blockReason = __('sms.gate.dailyCap', ['cap' => self::RECIPIENT_DAILY_CAP]);
            }
            if ($blockReason !== null) {
                $blockedRows[] = [
                    'id'              => (string) Str::uuid(),
                    'school_id'       => $schoolId,
                    'recipient_name'  => $r['name'],
                    'recipient_phone' => $r['phone'],
                    'body'            => $bodyByLang[$r['language']],
                    'type'            => $type,
                    'status'          => 'skipped',
                    'error_message'   => $blockReason,
                    'related_id'      => $relatedId,
                    'sent_by'         => $sentBy,
                    'created_at'      => now(),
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
            'id'              => (string) Str::uuid(),
            'school_id'       => $schoolId,
            'recipient_name'  => $r['name'],
            'recipient_phone' => $r['phone'],
            'body'            => $bodyByLang[$r['language']],
            'language'        => $r['language'],
            'type'            => $type,
            'status'          => 'pending',
            'related_id'      => $relatedId,
            'sent_by'         => $sentBy,
            'created_at'      => now(),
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
        foreach ($rows as $row) $byLang[$row['language']][] = $row;

        $succeeded = 0;
        $failed    = 0;

        foreach ($byLang as $lang => $langRows) {
            $phones = array_column($langRows, 'recipient_phone');
            $body   = $bodyByLang[$lang];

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
                    'status'       => 'sent',  // optimistic — real per-message status arrives via statusCallback
                    'provider_ref' => $providerRef,
                    'sent_at'      => now(),
                ]);
                $succeeded += count($langRows);
            } else {
                SmsMessage::whereIn('id', $ids)->update([
                    'status'        => 'failed',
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
            'total'     => count($rows) + $blocked,
            'succeeded' => $succeeded,
            'failed'    => $failed + $blocked,
        ];
    }
}

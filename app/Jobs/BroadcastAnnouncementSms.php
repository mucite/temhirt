<?php

namespace App\Jobs;

use App\Models\SmsMessage;
use App\Models\Student;
use App\Services\BillingGate;
use App\Services\SmsService;
use App\Support\EthiopianPhone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Send an announcement to N parents via SmsService::broadcast in the
 * background. Keeping this off the request thread is the difference
 * between an instant principal-experience ("queued, see SMS log") and a
 * 10-second hang waiting on the SMS provider.
 *
 * Retries: queue worker retries this job up to 3× with backoff before
 * marking it failed. Most failures are transient (provider timeout,
 * network blip), so retries cover the common cases without manual
 * intervention.
 *
 * Carries student IDs rather than phone snapshots so a parent who
 * updates their number between dispatch and delivery (quiet-hour
 * deferral, retry backoff) gets the SMS on the new phone.
 */
class BroadcastAnnouncementSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int,int> backoff in seconds between retries */
    public array $backoff = [10, 60, 300];

    /**
     * Per-attempt wall-clock cap. AfroGateway sets its own HTTP timeout
     * (30s on bulk endpoints) but a worker stuck on something else — DB
     * lock, half-closed socket past the HTTP layer — would pin a queue
     * slot indefinitely without this. 90s covers the per-language bulk
     * round-trip plus row inserts on a slow link, then the worker kills
     * the attempt and the retry framework takes over.
     */
    public int $timeout = 90;

    /**
     * @param  array<int,string>  $studentIds  recipients resolved at handle() time from these
     */
    public function __construct(
        public string $schoolId,
        public array $studentIds,
        public string $templateId,
        public array $variables,
        public ?string $relatedId = null,
        public ?string $sentBy = null,
    ) {}

    public function handle(SmsService $sms): void
    {
        // Drop any plan/cap state cached by a previous job in the same
        // worker — the school's topup balance or cap state may have
        // changed between job invocations.
        BillingGate::flush();

        // Re-fetch students at send time so the parent's *current* phone
        // wins. The dispatch site froze the recipient *set* (by ID), not
        // the phone numbers — so a phone update between dispatch and
        // delivery routes to the new number, not the stale one.
        $students = Student::where('school_id', $this->schoolId)
            ->whereIn('id', $this->studentIds)
            ->get(['id', 'parent_name', 'parent_phone', 'parent_language'])
            // Phones may have changed since dispatch — dedupe again so two
            // siblings now sharing a number still get one copy.
            ->unique(fn ($s) => EthiopianPhone::normalize((string) $s->parent_phone) ?? $s->parent_phone);

        // Retry safety: a crash after one language group's bulk send
        // means the retry would text those parents again. Skip anyone who
        // already has a row for this announcement (sent, queued or in
        // flight); a first attempt has none, so nothing is filtered.
        if ($this->relatedId !== null) {
            $alreadyHandled = SmsMessage::where('school_id', $this->schoolId)
                ->where('related_id', $this->relatedId)
                ->whereIn('status', ['sent', 'delivered', 'pending', 'scheduled'])
                ->pluck('recipient_phone')
                ->flip();
            $students = $students->reject(fn ($s) => $alreadyHandled->has(
                EthiopianPhone::normalize((string) $s->parent_phone)
                    ?? EthiopianPhone::toLenientE164((string) $s->parent_phone)
            ));
        }

        if ($students->isEmpty()) {
            return;
        }

        $sms->broadcast(
            $this->schoolId,
            $students->map(fn ($s) => $s->toSmsRecipient())->all(),
            $this->templateId,
            $this->variables,
            $this->relatedId,
            $this->sentBy,
        );
    }
}

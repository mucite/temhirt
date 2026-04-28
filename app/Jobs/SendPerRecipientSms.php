<?php

namespace App\Jobs;

use App\Services\BillingGate;
use App\Services\SmsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Send a templated SMS to many recipients where each recipient has their
 * own per-row variables (e.g. childName for absent_alert, tuition_note
 * for tuition_overdue). Cannot use SmsService::broadcast() — that path
 * renders one body per language and reuses it for everyone, which works
 * for announcements but not for parent-personalised messages.
 *
 * Loops $sms->send() inside the queue worker so the request that
 * triggered it (attendance save, principal "remind all overdue" click)
 * returns immediately. The teacher's UI is never blocked on the SMS
 * gateway, no matter how many absent students there are.
 *
 * Same anti-spam, quiet-hour, and billing gates apply per recipient —
 * the only thing that changes is who's waiting for the result.
 */
class SendPerRecipientSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    /** @var array<int,int> backoff in seconds between retries */
    public array $backoff = [10, 60, 300];

    /**
     * @param  array<int,array{
     *     name:string,
     *     phone:string,
     *     language?:string,
     *     vars?:array<string,mixed>,
     *     relatedId?:?string
     *  }>  $recipients
     */
    public function __construct(
        public string  $schoolId,
        public array   $recipients,
        public string  $templateId,
        public array   $sharedVars = [],
        public ?string $sentBy = null,
    ) {}

    public function handle(SmsService $sms): void
    {
        // Drop any plan/cap state cached by a previous job in the same
        // worker process — the school may have topped up or hit a cap
        // since that job ran. sendPerRecipient() will repopulate the memo
        // on its single status() call.
        BillingGate::flush();

        // One HTTP call to the gateway covers all recipients via
        // bulk_send_personalized. The job's wall-clock cost is now
        // dominated by that one round-trip, not N of them.
        $sms->sendPerRecipient(
            $this->schoolId,
            $this->recipients,
            $this->templateId,
            $this->sharedVars,
            $this->sentBy,
        );
    }
}
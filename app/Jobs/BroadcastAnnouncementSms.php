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
 * Send an announcement to N parents via SmsService::broadcast in the
 * background. Keeping this off the request thread is the difference
 * between an instant principal-experience ("queued, see SMS log") and a
 * 10-second hang waiting on the SMS provider.
 *
 * Retries: queue worker retries this job up to 3× with backoff before
 * marking it failed. Most failures are transient (provider timeout,
 * network blip), so retries cover the common cases without manual
 * intervention.
 */
class BroadcastAnnouncementSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    /** @var array<int,int> backoff in seconds between retries */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public string $schoolId,
        /** @var array<int,array{name:string, phone:string, language?:string}> */
        public array  $recipients,
        public string $templateId,
        public array  $variables,
        public ?string $relatedId = null,
        public ?string $sentBy = null,
    ) {}

    public function handle(SmsService $sms): void
    {
        // Drop any plan/cap state cached by a previous job in the same
        // worker — the school's topup balance or cap state may have
        // changed between job invocations.
        BillingGate::flush();

        $sms->broadcast(
            $this->schoolId,
            $this->recipients,
            $this->templateId,
            $this->variables,
            $this->relatedId,
            $this->sentBy,
        );
    }
}

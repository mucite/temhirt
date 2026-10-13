<?php

namespace App\Jobs;

use App\Services\SmsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Run one deliverDue() pass on the queue worker, right now.
 *
 * The scheduler only sweeps hourly (and at window / evening-push open)
 * so the database can scale to zero between ticks. Anything that makes
 * a scheduled row deliverable *between* sweeps — a principal resending
 * an expired SMS, a top-up lifting a school's cap — dispatches this job
 * instead of waiting up to an hour.
 *
 * When a pass fills a school's batch, there may be more due rows behind
 * it; the job re-dispatches itself so a 17:00 storm drains back-to-back
 * instead of one batch per hourly sweep. The claim in deliverDue() is
 * atomic, so overlapping passes are safe.
 */
class DeliverDueSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $batch = 500) {}

    public function handle(SmsService $sms): void
    {
        if ($sms->deliverDue($this->batch)['more']) {
            self::dispatch($this->batch);
        }
    }
}

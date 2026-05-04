<?php

namespace App\Jobs;

use App\Models\Student;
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
 *
 * The job carries student IDs (not phone snapshots) so the parent's
 * *current* phone is read at worker time. If a parent updates their
 * number between dispatch and delivery — quiet-hour deferral, retry
 * backoff, worker lag — the SMS lands on the new phone, not the stale
 * one captured when the request returned.
 */
class SendPerRecipientSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int,int> backoff in seconds between retries */
    public array $backoff = [10, 60, 300];

    /**
     * Per-attempt wall-clock cap. AfroGateway has its own HTTP timeout
     * (30s on bulk endpoints, 10s on single-send) but a worker hung on
     * something else — DB lock, half-closed socket past the HTTP layer
     * — would otherwise pin a queue slot indefinitely. 90s is generous
     * enough for templates + per-recipient logging + one bulk round-trip
     * on a slow link, then the worker kills the attempt and the retry
     * framework takes over.
     */
    public int $timeout = 90;

    /**
     * @param  array<int,string>  $studentIds  recipients resolved at handle() time from these
     * @param  array<string,array<string,mixed>>  $perStudentVars  student_id ⇒ template vars (childName, periods, etc.)
     */
    public function __construct(
        public string $schoolId,
        public array $studentIds,
        public string $templateId,
        public array $perStudentVars = [],
        public array $sharedVars = [],
        public ?string $sentBy = null,
    ) {}

    public function handle(SmsService $sms): void
    {
        // Drop any plan/cap state cached by a previous job in the same
        // worker process — the school may have topped up or hit a cap
        // since that job ran. sendPerRecipient() will repopulate the memo
        // on its single status() call.
        BillingGate::flush();

        // Re-fetch students at send time so the parent's *current* phone
        // wins over any snapshot taken at dispatch. School scope is
        // enforced even though the dispatch site already validated —
        // belt-and-suspenders against any caller that ever skips it.
        $students = Student::where('school_id', $this->schoolId)
            ->whereIn('id', $this->studentIds)
            ->get(['id', 'parent_name', 'parent_phone', 'parent_language']);

        if ($students->isEmpty()) {
            return;
        }

        $recipients = $students
            ->map(fn ($s) => $s->toSmsRecipient($this->perStudentVars[$s->id] ?? []))
            ->all();

        // One HTTP call to the gateway covers all recipients via
        // bulk_send_personalized. The job's wall-clock cost is now
        // dominated by that one round-trip, not N of them.
        $sms->sendPerRecipient(
            $this->schoolId,
            $recipients,
            $this->templateId,
            $this->sharedVars,
            $this->sentBy,
        );
    }
}

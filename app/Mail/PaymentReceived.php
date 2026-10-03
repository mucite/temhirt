<?php

namespace App\Mail;

use App\Models\School;
use App\Models\Subscription;
use App\Services\ChapaService;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Founder alert when a live Chapa payment (School Pass or SMS top-up)
 * is applied. Sent once per payment — ChapaService::activate() only
 * dispatches on the first, non-sandbox application. Queued so the
 * webhook response never waits on the mail provider.
 */
class PaymentReceived extends BrandedMail
{
    public function __construct(
        public Subscription $subscription,
        public School $school,
    ) {}

    public function planName(): string
    {
        return ChapaService::plans()[$this->subscription->plan]['name'] ?? $this->subscription->plan;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf(
                'Payment received: %s %s from %s',
                number_format($this->subscription->amount, 2),
                $this->subscription->currency,
                $this->school->name,
            ),
        );
    }

    protected function card(): array
    {
        $sub = $this->subscription;
        $amount = number_format($sub->amount, 2).' '.$sub->currency;
        $addis = 'Africa/Addis_Ababa';

        $rows = [
            'School' => $this->school->name,
            'Plan' => $this->planName(),
            'Amount' => $amount,
            'Paid at' => $sub->paid_at?->timezone($addis)->format('j M Y, H:i').' (Addis)',
        ];
        if ($sub->period_end) {
            $rows['Paid until'] = $sub->period_end->timezone($addis)->format('j M Y');
        }
        $rows['Chapa ref'] = $sub->provider_ref ?? '—';
        $rows['Transaction'] = $sub->id;

        return [
            'preheader' => "{$this->school->name} paid {$amount} for {$this->planName()}",
            'badge' => 'Payment received',
            'heading' => "{$amount} from {$this->school->name}",
            'intro' => "{$this->school->name} paid for {$this->planName()} via Chapa. The payment is already applied to their account.",
            'rows' => $rows,
            'cta' => ['label' => 'View school', 'url' => route('admin.schools.show', $this->school->id)],
            'footerNote' => 'Platform alert for the Temhirt support inbox.',
        ];
    }
}

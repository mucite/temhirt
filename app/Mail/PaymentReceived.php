<?php

namespace App\Mail;

use App\Models\School;
use App\Models\Subscription;
use App\Services\ChapaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Founder alert when a live Chapa payment (School Pass or SMS top-up)
 * is applied. Sent once per payment — ChapaService::activate() only
 * dispatches on the first, non-sandbox application. Queued so the
 * webhook response never waits on the mail provider.
 */
class PaymentReceived extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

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

    public function content(): Content
    {
        return new Content(
            text: 'mail.payment-received',
            with: ['planName' => $this->planName()],
        );
    }
}

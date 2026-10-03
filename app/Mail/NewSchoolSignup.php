<?php

namespace App\Mail;

use App\Models\School;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Founder alert when a school lands in the KYC queue — either a fresh
 * signup or a principal resubmitting after rejection. Goes to the
 * platform support inbox (services.support.email). Queued so a slow
 * mail provider never adds latency to the signup request.
 */
class NewSchoolSignup extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public School $school,
        public User $principal,
        public bool $resubmit = false,
    ) {}

    public function envelope(): Envelope
    {
        $prefix = $this->resubmit ? 'KYC resubmitted' : 'New school signup';

        return new Envelope(
            subject: $prefix.': '.$this->school->name,
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.new-school-signup',
        );
    }
}

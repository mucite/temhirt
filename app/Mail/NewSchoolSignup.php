<?php

namespace App\Mail;

use App\Models\School;
use App\Models\User;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Founder alert when a school lands in the KYC queue — either a fresh
 * signup or a principal resubmitting after rejection. Goes to the
 * platform support inbox (services.support.email). Queued so a slow
 * mail provider never adds latency to the signup request.
 */
class NewSchoolSignup extends BrandedMail
{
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

    protected function card(): array
    {
        $school = $this->school;
        $principal = $this->principal;

        return [
            'preheader' => "{$school->name} · {$school->city}, {$school->region} — waiting for KYC review",
            'badge' => $this->resubmit ? 'KYC resubmitted' : 'New school',
            'heading' => $this->resubmit
                ? "{$school->name} resubmitted KYC"
                : "{$school->name} just signed up",
            'intro' => $this->resubmit
                ? 'The principal updated their school details after a rejection. The school is back in the review queue.'
                : 'A new school created an account and is waiting for KYC review before it can send SMS.',
            'rows' => [
                'School' => $school->name,
                'License' => $school->license_number,
                'Location' => "{$school->city}, {$school->region}",
                'School phone' => $school->phone,
                'Principal' => $principal->name,
                'Phone' => $principal->phone,
                'Email' => $principal->email,
            ],
            'cta' => ['label' => 'Review school', 'url' => route('admin.schools.show', $school->id)],
            'footerNote' => 'Platform alert for the Temhirt support inbox.',
        ];
    }
}

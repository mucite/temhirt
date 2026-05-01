<?php

namespace App\Mail;

use App\Models\Invite;
use App\Models\School;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Teacher-invite email. Sent right after an Invite row is created, so
 * the teacher receives the join URL in their inbox without the principal
 * having to copy-paste it into WhatsApp / SMS / a sticky note.
 *
 * Reply-to is the inviter (the principal), not the platform — if the
 * teacher has questions, they should reach the school, not us.
 */
class TeacherInviteMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Invite $invite,
        public School $school,
        public User $inviter,
        public string $joinUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('mail.teacherInvite.subject', [
                'school' => $this->school->name,
            ]),
            replyTo: [new Address($this->inviter->email, $this->inviter->name)],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.teacher-invite',
            with: [
                'inviteName' => $this->invite->name,
                'schoolName' => $this->school->name,
                'inviterName' => $this->inviter->name,
                'role' => $this->invite->role,
                'joinUrl' => $this->joinUrl,
                'expiresAt' => $this->invite->expires_at,
            ],
        );
    }
}

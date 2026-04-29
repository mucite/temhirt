<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email mirror of the account_changed SMS. Sent to the OLD email
 * whenever a sensitive field on the principal's account changes
 * (name, email, phone, password). Same intent as the SMS — give the
 * legitimate owner a tripwire when a session is stolen — and goes
 * to the OLD email for the same reason: an attacker who just
 * rotated the email can't suppress the alert that lands in the
 * legit owner's inbox.
 *
 * The mail driver defaults to `log` (see config/mail.php), so out
 * of the box this writes to storage/logs/laravel.log. Production
 * flips MAIL_MAILER to `ses` / `smtp` / `postmark` etc.
 */
class AccountChanged extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public string $what,
        public string $schoolName,
        public string $supportPhone,
        public string $supportEmail,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '[Temhirt] Your account '.$this->what.' was just changed',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.account-changed',
            with: [
                'name' => $this->name,
                'what' => $this->what,
                'schoolName' => $this->schoolName,
                'supportPhone' => $this->supportPhone,
                'supportEmail' => $this->supportEmail,
            ],
        );
    }
}

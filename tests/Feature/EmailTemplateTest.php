<?php

namespace Tests\Feature;

use App\Mail\BrandedMail;
use App\Mail\NewSchoolSignup;
use App\Mail\PaymentReceived;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Every email shares one branded layout: BrandedMail subclasses render
 * through mail.layouts.html/text, and Laravel markdown mail uses the
 * matching temhirt theme.
 */
class EmailTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_any_branded_mail_renders_card_in_shared_layout(): void
    {
        $mail = new class extends BrandedMail
        {
            public function envelope(): Envelope
            {
                return new Envelope(subject: 'Hello');
            }

            protected function card(): array
            {
                return [
                    'preheader' => 'Preview line',
                    'badge' => 'Notice',
                    'heading' => 'Heading <b>here</b>',
                    'intro' => 'Intro copy.',
                    'rows' => ['Key' => 'Value & more'],
                    'cta' => ['label' => 'Open', 'url' => 'https://example.test/x'],
                    'footerNote' => 'Footer note.',
                ];
            }
        };

        $html = $mail->render();
        $this->assertStringContainsString('Temhirt', $html);
        $this->assertStringContainsString('Preview line', $html);
        $this->assertStringContainsString('Footer note.', $html);
        $this->assertStringContainsString('href="https://example.test/x"', $html);
        // User-supplied values are escaped in HTML.
        $this->assertStringContainsString('Heading &lt;b&gt;here&lt;/b&gt;', $html);
        $this->assertStringContainsString('Value &amp; more', $html);

        $mail->assertSeeInText('Heading <b>here</b>');
        $mail->assertSeeInText('Value & more');
        $mail->assertSeeInText('Open: https://example.test/x');
        $mail->assertSeeInText('Footer note.');
    }

    public function test_alert_mails_use_the_shared_layout(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['name' => 'Bole & Sons Primary']]);
        $sub = Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 19900,
            'currency' => 'ETB',
            'status' => 'paid',
            'paid_at' => now(),
            'period_end' => now()->addDays(90),
            'provider_ref' => 'chapa-xyz',
            'created_at' => now(),
        ]);

        foreach ([
            new NewSchoolSignup($ctx['school'], $ctx['user']),
            new PaymentReceived($sub, $ctx['school']),
        ] as $mail) {
            $this->assertInstanceOf(BrandedMail::class, $mail);
            $html = $mail->render();
            $this->assertStringContainsString('Bole &amp; Sons Primary', $html);
            $this->assertStringContainsString(route('admin.schools.show', $ctx['school']->id), $html);
            $mail->assertSeeInText('Bole & Sons Primary');
        }
    }

    public function test_markdown_notifications_use_the_temhirt_theme(): void
    {
        $html = (string) (new MailMessage)
            ->greeting('Hi')
            ->line('Body')
            ->action('Go', 'https://example.test/go')
            ->render();

        // Brand accent from temhirt.css is inlined; Laravel's default ink isn't.
        $this->assertStringContainsStringIgnoringCase('#1F3F73', $html);
        $this->assertStringNotContainsStringIgnoringCase('#18181b', $html);
        $this->assertStringNotContainsString('notification-logo', $html);
    }
}

<?php

namespace Tests\Feature;

use App\Mail\PaymentReceived;
use App\Models\Subscription;
use App\Services\ChapaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Every live Chapa payment emails the support inbox exactly once,
 * however many of webhook / callback / return page / sweep deliver it.
 */
class PaymentReceivedAlertTest extends TestCase
{
    use RefreshDatabase;

    private function pendingSub(string $plan = 'school', array $overrides = []): array
    {
        $ctx = $this->actingAsPrincipal([
            'school' => ['name' => 'Bole Primary', 'plan' => 'trial', 'trial_ends_at' => now()->addDays(7)],
        ]);

        $sub = Subscription::create(array_merge([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => $plan,
            'amount' => $plan === 'school' ? 19900 : 1750,
            'currency' => 'ETB',
            'status' => 'pending',
            'created_at' => now(),
        ], $overrides));

        return [$ctx, $sub];
    }

    public function test_school_pass_payment_emails_support_inbox(): void
    {
        Mail::fake();
        config(['services.support.email' => 'info@easymaz.app']);
        [$ctx, $sub] = $this->pendingSub();

        app(ChapaService::class)->activate($sub->id, 'chapa-ref-1');

        Mail::assertQueued(PaymentReceived::class, function (PaymentReceived $mail) use ($ctx, $sub) {
            return $mail->hasTo('info@easymaz.app')
                && $mail->subscription->is($sub)
                && $mail->subscription->status === 'paid'
                && $mail->school->is($ctx['school']);
        });
    }

    public function test_topup_payment_emails_support_inbox(): void
    {
        Mail::fake();
        [, $sub] = $this->pendingSub('topup_1k');

        app(ChapaService::class)->activate($sub->id, 'chapa-ref-2');

        Mail::assertQueued(PaymentReceived::class, fn (PaymentReceived $mail) => $mail->subscription->is($sub)
            && $mail->planName() === 'SMS Top-up · 1,000');
    }

    public function test_duplicate_deliveries_email_only_once(): void
    {
        Mail::fake();
        [, $sub] = $this->pendingSub();
        $chapa = app(ChapaService::class);

        $chapa->activate($sub->id, 'chapa-ref-3');
        $second = $chapa->activate($sub->id, 'chapa-ref-3');

        $this->assertTrue($second['alreadyApplied']);
        Mail::assertQueuedCount(1);
    }

    public function test_sandbox_payment_does_not_email(): void
    {
        Mail::fake();
        [, $sub] = $this->pendingSub('school', ['is_sandbox' => true]);

        $result = app(ChapaService::class)->activate($sub->id, 'chapa-ref-4');

        $this->assertTrue($result['sandbox']);
        Mail::assertNothingQueued();
    }

    public function test_activation_survives_mail_failure(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('mail provider down'));
        [$ctx, $sub] = $this->pendingSub();

        $result = app(ChapaService::class)->activate($sub->id, 'chapa-ref-5');

        $this->assertTrue($result['ok']);
        $this->assertSame('paid', $sub->fresh()->status);
        $this->assertSame('school', $ctx['school']->fresh()->plan);
    }

    public function test_email_round_trips_through_queue_with_payment_details(): void
    {
        config(['mail.default' => 'array', 'services.support.email' => 'info@easymaz.app']);
        $sent = [];
        Event::listen(MessageSent::class, function (MessageSent $e) use (&$sent) {
            $sent[] = $e->message;
        });
        [, $sub] = $this->pendingSub();

        app(ChapaService::class)->activate($sub->id, 'chapa-ref-6');

        $this->assertCount(1, $sent);
        $this->assertSame('info@easymaz.app', $sent[0]->getTo()[0]->getAddress());
        $this->assertSame('Payment received: 19,900.00 ETB from Bole Primary', $sent[0]->getSubject());
        $body = $sent[0]->getTextBody();
        $this->assertStringContainsString('School Pass', $body);
        $this->assertStringContainsString('chapa-ref-6', $body);
        $this->assertStringContainsString('Paid until:', $body);
    }
}

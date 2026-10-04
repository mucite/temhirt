<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The verification code is only reported as sent when it was.
 *
 * Both the first send after sign-up and "Resend the code" ignored what SmsService answered and said
 * "Code sent to …" regardless — so a principal whose SMS was refused (no sender allocated, no
 * credit) waited for a message that was never coming.
 */
class VerifyPhoneSmsFailureTest extends TestCase
{
    use RefreshDatabase;

    private function unverifiedPrincipal(array $school = []): array
    {
        return $this->actingAsPrincipal(['user' => ['phone_verified_at' => null], 'school' => $school]);
    }

    /** No sender anywhere — the school has none and there is no platform default — so SmsService refuses. */
    private function noSender(): array
    {
        config(['services.sms.sender' => '']);

        return $this->unverifiedPrincipal(['sms_sender' => null]);
    }

    public function test_a_refused_resend_says_so_instead_of_claiming_it_was_sent(): void
    {
        $this->noSender();

        $this->from('/verify-phone')
            ->post('/verify-phone/send')
            ->assertRedirect('/verify-phone')
            ->assertSessionHas('error', __('auth.verify.smsFailed'))
            ->assertSessionMissing('toast');
    }

    public function test_a_refused_first_send_shows_the_failure_on_the_page(): void
    {
        $this->noSender();

        $this->get('/verify-phone?send=1')
            ->assertOk()
            ->assertSee(__('auth.verify.smsFailed'));
    }

    public function test_a_send_that_went_out_is_still_reported_as_sent(): void
    {
        $ctx = $this->unverifiedPrincipal();

        $this->from('/verify-phone')
            ->post('/verify-phone/send')
            ->assertSessionHas('toast', __('auth.verify.sent', ['phone' => $ctx['user']->phone]))
            ->assertSessionMissing('error');
    }
}

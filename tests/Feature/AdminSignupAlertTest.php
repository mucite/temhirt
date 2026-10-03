<?php

namespace Tests\Feature;

use App\Mail\NewSchoolSignup;
use App\Models\School;
use App\Models\SmsMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * New-school alerts go to the support inbox by email (not SMS to the
 * founder's phone) — both on fresh signup and on KYC resubmit.
 */
class AdminSignupAlertTest extends TestCase
{
    use RefreshDatabase;

    private function signupPayload(array $overrides = []): array
    {
        return array_merge([
            'school_name' => 'Kidus Yared Academy',
            'school_phone' => '0911223344',
            'license_number' => 'AAEB-PRI-2026-0001',
            'region' => 'Addis Ababa',
            'city' => 'Bole',
            'principal_name' => 'Selam Tesfaye',
            'principal_phone' => '0922334455',
            'email' => 'selam@kidusyared.test',
            'password' => 'correct-horse-battery-staple-9',
        ], $overrides);
    }

    public function test_signup_emails_support_inbox_with_school_details(): void
    {
        Mail::fake();
        config(['services.support.email' => 'info@easymaz.app']);

        $this->post('/signup', $this->signupPayload())->assertRedirect();

        $school = School::where('name', 'Kidus Yared Academy')->firstOrFail();

        Mail::assertQueued(NewSchoolSignup::class, function (NewSchoolSignup $mail) use ($school) {
            return $mail->hasTo('info@easymaz.app')
                && $mail->school->is($school)
                && $mail->principal->email === 'selam@kidusyared.test'
                && $mail->resubmit === false;
        });
        Mail::assertQueuedCount(1);
    }

    public function test_signup_no_longer_sends_admin_sms(): void
    {
        Mail::fake();
        config(['services.support.phone' => '0911999888']);

        $this->post('/signup', $this->signupPayload())->assertRedirect();

        $this->assertSame(0, SmsMessage::withoutGlobalScopes()->where('recipient_phone', 'like', '%911999888')->count());
    }

    public function test_queued_signup_email_round_trips_through_queue_and_is_delivered(): void
    {
        // No Mail::fake — exercise the real queue job (sync in tests) so
        // model serialization + view rendering are covered end to end.
        config(['mail.default' => 'array', 'services.support.email' => 'info@easymaz.app']);

        $sent = [];
        Event::listen(MessageSent::class, function (MessageSent $e) use (&$sent) {
            $sent[] = $e->message;
        });

        $this->post('/signup', $this->signupPayload())->assertRedirect();

        $this->assertCount(1, $sent);
        $email = $sent[0];
        $this->assertSame('info@easymaz.app', $email->getTo()[0]->getAddress());
        $this->assertSame('New school signup: Kidus Yared Academy', $email->getSubject());
        $this->assertStringContainsString('selam@kidusyared.test', $email->getTextBody());
    }

    public function test_signup_skips_email_when_support_email_unset(): void
    {
        Mail::fake();
        config(['services.support.email' => '']);

        $this->post('/signup', $this->signupPayload())->assertRedirect();

        $this->assertSame(1, School::where('name', 'Kidus Yared Academy')->count());
        Mail::assertNothingQueued();
    }

    public function test_signup_succeeds_even_if_mail_throws(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('mail provider down'));

        $this->post('/signup', $this->signupPayload())->assertRedirect('/verify-phone?send=1');

        $this->assertSame(1, School::where('name', 'Kidus Yared Academy')->count());
    }

    public function test_kyc_resubmit_emails_support_inbox_flagged_as_resubmit(): void
    {
        Mail::fake();
        config(['services.support.email' => 'info@easymaz.app']);

        $ctx = $this->actingAsPrincipal(['school' => ['kyc_status' => 'rejected']]);

        $this->post('/settings/school/resubmit-kyc', [
            'name' => 'Bole Primary School',
            'license_number' => 'AAEB-PRI-2024-1234',
            'region' => 'Oromia',
            'city' => 'Bishoftu',
        ])->assertRedirect(route('settings.school'));

        Mail::assertQueued(NewSchoolSignup::class, function (NewSchoolSignup $mail) use ($ctx) {
            return $mail->hasTo('info@easymaz.app')
                && $mail->school->is($ctx['school'])
                && $mail->school->name === 'Bole Primary School'
                && $mail->resubmit === true;
        });
    }

    public function test_email_body_and_subject_render(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['name' => 'Bole & Sons Primary']]);

        $mail = new NewSchoolSignup($ctx['school'], $ctx['user']);

        $mail->assertHasSubject('New school signup: Bole & Sons Primary');
        $mail->assertSeeInText('Bole & Sons Primary');
        $mail->assertSeeInText($ctx['user']->phone);
        $mail->assertSeeInText(route('admin.schools.show', $ctx['school']->id));

        (new NewSchoolSignup($ctx['school'], $ctx['user'], resubmit: true))
            ->assertHasSubject('KYC resubmitted: Bole & Sons Primary');
    }
}

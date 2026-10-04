<?php

namespace Tests\Feature;

use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use App\Sms\Templates;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\CapturingSmsGateway;
use Tests\TestCase;

/**
 * A verification or reset code is sent, never kept.
 *
 * Reset codes are stored hashed in their own table, but the SMS log kept the message as written —
 * "your password reset code is K7M2…" — so a live code sat in sms_messages.body for its whole life.
 * The stored copy now has the code masked; the gateway still sends the real one.
 */
class SmsSecretMaskingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{body:string, segments:int} */
    private function stored(string $id): array
    {
        $row = TenantContext::runWithout(fn () => DB::table('sms_messages')->where('id', $id)->first());

        return ['body' => (string) $row->body, 'segments' => (int) $row->segments];
    }

    public function test_reset_and_verification_codes_are_masked_in_storage_but_sent_in_full(): void
    {
        $ctx = $this->actingAsPrincipal();
        $gateway = new CapturingSmsGateway;
        $this->app->instance(SmsGateway::class, $gateway);
        $sms = app(SmsService::class);

        foreach ([
            ['password_reset', ['name' => 'Abebe', 'code' => 'K7M2PQRS', 'schoolName' => 'Test'], 'en'],
            ['password_reset', ['name' => 'Abebe', 'code' => 'K7M2PQRS', 'schoolName' => 'Test'], 'am'],
            ['phone_otp', ['code' => '483920', 'schoolName' => 'Test'], 'am'],
        ] as [$template, $vars, $lang]) {
            $result = $sms->send($ctx['school']->id, 'Abebe', '0911000222', $template, $vars, $lang);
            $this->assertTrue($result['ok']);

            $sent = $gateway->lastBodyTo('0911000222');
            $kept = $this->stored($result['id']);

            $this->assertStringContainsString($vars['code'], $sent, "the $template SMS carries the real code");
            $this->assertStringNotContainsString($vars['code'], $kept['body'], "the stored $template does not");
            $this->assertStringContainsString(str_repeat('*', strlen($vars['code'])), $kept['body']);
            $this->assertSame(mb_strlen($sent), mb_strlen($kept['body']), 'same length, so the same segment count');
        }
    }

    public function test_other_messages_are_stored_as_sent(): void
    {
        $this->assertSame(
            'Your code word is ABC',
            Templates::maskSecrets('custom_message', 'Your code word is ABC', ['code' => 'ABC']),
            'only the verification and reset templates carry a secret',
        );
    }
}

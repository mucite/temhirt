<?php

namespace Tests\Unit;

use App\Services\Sms\AfroGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pins down the rejection-reason parser. AfroMessage returns 200-with-
 * acknowledge=error for many failure modes; the actual error text
 * lives in different shapes depending on endpoint and tier. This file
 * locks the parser to every shape we've actually observed.
 */
class AfroGatewayErrorParserTest extends TestCase
{
    /**
     * The shape that prompted this test — bare-string entries in
     * response.errors[] containing AfroMessage's verbose sender-not-
     * approved text. Principal sees a SHORT category ("Sender name
     * not approved…"), full raw payload still goes to logs.
     */
    public function test_categorises_sender_not_approved_to_short_reason(): void
    {
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'response' => [
                    'errors' => [
                        'Either your sender id/name or the identifier(short code) you use are invalid. Please check if you have access to the short code you are using or you have your sender id approved before sending messages. Contact support if problem persists.',
                    ],
                ],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'INVALID');

        $this->assertFalse($result['success']);
        // Short, principal-friendly category — NOT the verbose AfroMessage paragraph.
        $this->assertSame('SMS provider: Sender name not approved yet — contact support to register it', $result['error']);
    }

    public function test_categorises_balance_keyword_to_credit_reason(): void
    {
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'response' => ['errors' => ['Insufficient balance to deliver this campaign']],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertSame('SMS provider: SMS provider out of credit — contact support', $result['error']);
    }

    public function test_categorises_unauthorised_to_auth_reason(): void
    {
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'response' => [
                    'errors' => [
                        ['code' => 401, 'description' => 'Unauthorised — token expired'],
                    ],
                ],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertSame('SMS provider: SMS provider authentication failed — contact support', $result['error']);
    }

    public function test_unknown_keyword_falls_back_to_generic_short_reason(): void
    {
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'message' => 'rate limit exceeded for this hour',
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertSame('SMS provider: SMS provider rejected the message — contact support', $result['error']);
    }

    public function test_unknown_payload_shape_falls_through_to_snippet(): void
    {
        // Defensive: when AfroMessage rejects with a shape we don't
        // recognise (no errors[], no message, no error fields), the
        // raw extraction returns null and the caller dumps a payload
        // snippet so we can teach the parser the new shape on the
        // next pass. The principal sees the snippet — ugly, but
        // visible diagnostics beat silent failures.
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'response' => ['weird' => 'shape'],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('rejected (200)', $result['error']);
        $this->assertStringContainsString('weird', $result['error']);
    }

    public function test_acknowledge_success_still_returns_ok(): void
    {
        // Sanity — the new parser must not regress the success path.
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'success',
                'response' => ['message_id' => 'abc-123'],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertTrue($result['success']);
        $this->assertSame('abc-123', $result['providerRef']);
    }
}

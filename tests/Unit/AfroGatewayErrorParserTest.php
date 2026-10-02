<?php

namespace Tests\Unit;

use App\Services\Sms\AfroGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pins down the rejection-reason parser. The gateway returns 200-with-
 * acknowledge=error for many failure modes; the actual error text
 * lives in different shapes depending on endpoint and tier. This file
 * locks the parser to every shape we've actually observed.
 */
class AfroGatewayErrorParserTest extends TestCase
{
    /**
     * The shape that prompted this test — bare-string entries in
     * response.errors[] containing the gateway's verbose sender-not-
     * approved text. Principal sees a SHORT category ("Sender name
     * not approved…"), full raw payload still goes to logs.
     */
    public function test_categorises_sender_not_approved_to_translation_key(): void
    {
        // The gateway returns a translation KEY for known categories.
        // The view renders error_message through __() so the principal
        // sees the localised string at display time. Storing the key
        // (not the rendered string) keeps Amharic + English working
        // from a single audit row without a per-locale write.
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
        $this->assertSame('sms.error.senderNotApproved', $result['error']);
    }

    public function test_categorises_balance_keyword_to_out_of_credit_key(): void
    {
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'response' => ['errors' => ['Insufficient balance to deliver this campaign']],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertSame('sms.error.outOfCredit', $result['error']);
    }

    public function test_categorises_unauthorised_to_auth_key(): void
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
        $this->assertSame('sms.error.authProblem', $result['error']);
    }

    public function test_unknown_keyword_falls_back_to_refused_key(): void
    {
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'message' => 'rate limit exceeded for this hour',
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertSame('sms.error.refused', $result['error']);
        // The catch-all hides the provider's wording from schools, so
        // the verbatim text rides along for the operator views.
        $this->assertSame('rate limit exceeded for this hour', $result['providerError']);
    }

    public function test_unrecognised_payload_keeps_the_whole_payload_as_provider_error(): void
    {
        Http::fake([
            'api.afromessage.com/*' => Http::response(['acknowledge' => 'error', 'response' => ['code' => 42]], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertSame('sms.error.unexpectedResponse', $result['error']);
        $this->assertSame('{"acknowledge":"error","response":{"code":42}}', $result['providerError']);
    }

    public function test_unknown_payload_shape_uses_unexpected_response_key(): void
    {
        // Defensive: when the SMS gateway rejects with a shape we don't
        // recognise, the parser logs the full payload and returns
        // a translation-key for the principal. Same translation
        // pipeline; no JSON snippet leaking into the SMS log row.
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'response' => ['weird' => 'shape'],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertSame('sms.error.unexpectedResponse', $result['error']);
    }

    public function test_bulk_sender_permission_rejection_is_not_miscategorised_as_invalid_phone(): void
    {
        // The UAT-discovered bug: the gateway's bulk endpoint rejected
        // an entire 7-recipient announcement with text that mentioned
        // "phone numbers" — but the actual cause was sender-id approval.
        // Earlier the keyword "phone" alone tagged the whole batch as
        // invalidPhone, so schools chased ghosts in their parent
        // contact list while sender-id was the real problem. Permission
        // keywords ("approved" / "authorized") must pre-empt the phone
        // bucket so the principal sees a sender-permission category.
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'response' => [
                    'errors' => [
                        'Phone numbers in this request are not authorized for this sender id. Please get the sender approved before sending bulk campaigns.',
                    ],
                ],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertSame('sms.error.senderNotApproved', $result['error'],
            'sender-permission keywords must beat the phone keyword in categorisation');
    }

    public function test_genuine_invalid_phone_format_still_categorises_as_invalid_phone(): void
    {
        // Don't over-correct — when the gateway actually means "this
        // phone is malformed" we still want the invalidPhone bucket.
        // "phone format" is the malformedness keyword combo.
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'response' => [
                    'errors' => [
                        'Invalid phone number format — must be E.164.',
                    ],
                ],
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertSame('sms.error.invalidPhone', $result['error']);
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

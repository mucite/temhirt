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
     * response.errors[]. Pre-fix, the parser only checked errors[0].
     * description / .message and fell through to the unhelpful
     * "status 200" string. Real principal-facing reason now surfaces.
     */
    public function test_parses_bare_string_in_errors_array(): void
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
        $this->assertStringContainsString('your sender id/name or the identifier', $result['error']);
        $this->assertStringStartsWith('SMS provider:', $result['error']);
    }

    public function test_parses_object_entry_with_description_in_errors_array(): void
    {
        // Older AfroMessage variants returned errors as objects with
        // a 'description' field. Still in the wild on some endpoints.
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
        $this->assertStringContainsString('Unauthorised — token expired', $result['error']);
    }

    public function test_falls_back_to_root_message_when_response_is_empty(): void
    {
        Http::fake([
            'api.afromessage.com/*' => Http::response([
                'acknowledge' => 'error',
                'message' => 'rate limit exceeded',
            ], 200),
        ]);

        $result = (new AfroGateway)->send('+251911000222', 'hi', 'TESTSND');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('rate limit exceeded', $result['error']);
    }

    public function test_unknown_payload_shape_falls_through_to_snippet(): void
    {
        // Defensive: when AfroMessage rejects with a shape we don't
        // recognise, the principal still sees a snippet of what came
        // back instead of the old contradictory "status 200" string.
        // The bare warning gets logged so we can teach the parser
        // the new shape on next pass.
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

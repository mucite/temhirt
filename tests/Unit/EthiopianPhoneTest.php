<?php

namespace Tests\Unit;

use App\Support\EthiopianPhone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Phone normalization is the single guard between user input (any of
 * "0911 23 45 67", "+251911234567", "911234567") and the SMS gateway
 * (which only accepts "0911234567"). A miss here means SMS silently
 * fails for every parent who entered their number with a "+251". So
 * every shape gets a row.
 */
class EthiopianPhoneTest extends TestCase
{
    public static function normalizeCases(): array
    {
        return [
            // E.164 with country code
            'plus 251' => ['+251911234567', '0911234567'],
            'plus 251 spaced' => ['+251 911 234 567', '0911234567'],
            'just 251 prefix' => ['251911234567', '0911234567'],

            // Local 0-prefixed forms
            'local 09' => ['0911234567', '0911234567'],
            'local 09 spaced' => ['0911 234 567', '0911234567'],
            'local 09 dashed' => ['0911-234-567', '0911234567'],

            // 9-prefix without leading 0 — Ethiopian carrier shortcut
            'just 9 prefix' => ['911234567',  '0911234567'],
            // Safaricom with the 0 stripped by Excel
            'just 7 prefix' => ['711234567',  '0711234567'],
            'local 07' => ['0711234567', '0711234567'],

            // Garbage / out-of-range — returns null
            'too short' => ['09112345',   null],
            'too long' => ['091123456789', null],
            'wrong country' => ['+1 555 1234567', null],
            'all letters' => ['hello',      null],
            'empty' => ['',           null],
            // 8-zero-prefix is not a real Ethiopian shape; reject.
            'starts wrong' => ['1234567890', null],
        ];
    }

    #[DataProvider('normalizeCases')]
    public function test_normalize(string $input, ?string $expected): void
    {
        $this->assertSame($expected, EthiopianPhone::normalize($input));
    }

    public function test_to_e164_round_trips(): void
    {
        $this->assertSame('+251911234567', EthiopianPhone::toE164('0911234567'));
        $this->assertSame('+251911234567', EthiopianPhone::toE164('+251911234567'));
        $this->assertSame('+251911234567', EthiopianPhone::toE164('911234567'));
        $this->assertNull(EthiopianPhone::toE164('garbage'));
    }

    public function test_to_lenient_e164_accepts_borderline_plus_251_inputs(): void
    {
        // Canonical shapes still resolve cleanly.
        $this->assertSame('+251911234567', EthiopianPhone::toLenientE164('+251911234567'));
        $this->assertSame('+251911234567', EthiopianPhone::toLenientE164('0911234567'));
        $this->assertSame('+251911234567', EthiopianPhone::toLenientE164('911234567'));

        // Long suffix — strict normalize() refuses it, but pass it
        // through as E.164 and let the gateway decide.
        $this->assertSame('+2519112345678', EthiopianPhone::toLenientE164('+2519112345678'));

        // Short suffix — one digit missing, always a typo. Refused so
        // the school sees "Invalid phone number", not a provider error.
        $this->assertNull(EthiopianPhone::toLenientE164('+25193988279'));
        $this->assertNull(EthiopianPhone::toLenientE164('25193988279'));
        $this->assertNull(EthiopianPhone::toLenientE164('093988279'));
        $this->assertNull(EthiopianPhone::toLenientE164('93988279'));

        // Genuine garbage still rejected.
        $this->assertNull(EthiopianPhone::toLenientE164(''));
        $this->assertNull(EthiopianPhone::toLenientE164('hello'));
        $this->assertNull(EthiopianPhone::toLenientE164('+1 555 1234567'));
    }

    public function test_input_pattern_accepts_every_shape_normalize_understands(): void
    {
        // INPUT_PATTERN backs the HTML5 `pattern` attribute on phone
        // fields — browsers reject submissions that don't match before
        // ever hitting the server. It must accept every shape the
        // server-side normalize() understands or the UX silently
        // rejects valid input. This regex is the lockstep guarantee.
        foreach (['0911234567', '911234567', '+251911234567', '251911234567'] as $valid) {
            $this->assertMatchesRegularExpression(
                EthiopianPhone::INPUT_PATTERN, $valid,
                "INPUT_PATTERN should accept '{$valid}'"
            );
        }
        foreach (['1234567890', '+1 555 1234567', 'hello', '', '+25190'] as $invalid) {
            $this->assertDoesNotMatchRegularExpression(
                EthiopianPhone::INPUT_PATTERN, $invalid,
                "INPUT_PATTERN should reject '{$invalid}'"
            );
        }
    }
}

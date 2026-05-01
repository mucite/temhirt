<?php

namespace App\Support;

/**
 * Ethiopian mobile-phone normalization. Provider-agnostic — the phone
 * format isn't tied to which SMS gateway we use.
 */
final class EthiopianPhone
{
    /**
     * Validation pattern for the canonical persisted shape — local
     * 10-digit "0XXXXXXXXX". Use as `'regex:'.EthiopianPhone::PATTERN`
     * in FormRequest / validate() rules so every form enforces the same
     * shape; if Ethiopia ever moves to 11-digit numbers we change one
     * line. Tilde delimiters so callers don't need to escape slashes.
     */
    public const PATTERN = '~^0\d{9}$~';

    /**
     * Lenient pattern for raw user input — accepts every shape normalize()
     * understands: local 0XXXXXXXXX, bare 9XXXXXXXX, and the +251 / 251
     * international forms (with optional spaces / dashes that the form
     * request strips before validating). FormRequests pair this with
     * prepareForValidation() so the DB still ends up with canonical
     * 0XXXXXXXXX. Anchored + tilde-delimited like PATTERN.
     */
    public const INPUT_PATTERN = '~^(0\d{9}|9\d{8}|\+?251\d{9})$~';

    /**
     * Normalize an Ethiopian phone number to 10-digit "0XXXXXXXXX" form.
     * Returns null when the input doesn't look like a valid Ethiopian phone.
     */
    public static function normalize(string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (str_starts_with($digits, '251') && strlen($digits) === 12) {
            return '0'.substr($digits, 3);
        }
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return $digits;
        }
        if (strlen($digits) === 9 && str_starts_with($digits, '9')) {
            return '0'.$digits;
        }

        return null;
    }

    /**
     * E.164 form (`+251XXXXXXXXX`). Some payment providers (Chapa) prefer
     * this shape over the local `0XXXXXXXXX` we use internally.
     */
    public static function toE164(string $phone): ?string
    {
        $local = self::normalize($phone);

        return $local ? '+251'.substr($local, 1) : null;
    }
}

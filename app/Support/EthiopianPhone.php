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
     * understands: local 0XXXXXXXXX, bare 9XXXXXXXX / 7XXXXXXXX, and the +251 / 251
     * international forms (with optional spaces / dashes that the form
     * request strips before validating). FormRequests pair this with
     * prepareForValidation() so the DB still ends up with canonical
     * 0XXXXXXXXX. Anchored + tilde-delimited like PATTERN.
     */
    public const INPUT_PATTERN = '~^(0\d{9}|[79]\d{8}|\+?251\d{9})$~';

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
        // Bare 9 digits: the leading 0 dropped, as Excel does to number
        // cells. 9… is Ethio Telecom, 7… Safaricom Ethiopia.
        if (strlen($digits) === 9 && ($digits[0] === '9' || $digits[0] === '7')) {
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

    /**
     * Permissive E.164 for the SMS gateway boundary. Accepts +251-prefixed
     * inputs with a 9-or-10-digit suffix (and the equivalent local
     * 0-prefixed / bare-9 shapes), returning `+251XXXX…` so the gateway
     * receives a fully-qualified number it can validate on its end.
     *
     * An 8-digit suffix is refused here: no Ethiopian number is that
     * short, so it's always a typo. AfroMessage rejected those with text
     * our categoriser couldn't place, which showed schools a vague
     * "Refused by SMS provider" instead of "Invalid phone number".
     *
     * Used as a fallback: SmsService::send tries the strict normalize()
     * first (so canonical mobile inputs keep producing the 10-digit
     * local form the rest of the app stores and matches on) and only
     * falls through to this function when normalize returns null.
     *
     * Per AfroMessage developer docs (https://afromessage.com/docs),
     * the API accepts E.164 destinations and returns specific delivery
     * errors when a number isn't reachable. Passing borderline inputs
     * through and surfacing the gateway's actual reason is more useful
     * than refusing every non-canonical shape with a blanket "invalid
     * phone number" at our boundary.
     */
    public static function toLenientE164(string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        // Country-code prefixed: accept 251 + 9-or-10 digit suffix.
        if (str_starts_with($digits, '251') && strlen($digits) >= 12 && strlen($digits) <= 13) {
            return '+'.$digits;
        }

        // Local 0-prefixed: same suffix tolerance after stripping the 0.
        if (str_starts_with($digits, '0') && strlen($digits) >= 10 && strlen($digits) <= 11) {
            return '+251'.substr($digits, 1);
        }

        // Bare 9-prefix (Ethio Telecom carrier shortcut): same tolerance.
        if (str_starts_with($digits, '9') && strlen($digits) >= 9 && strlen($digits) <= 10) {
            return '+251'.$digits;
        }

        return null;
    }
}

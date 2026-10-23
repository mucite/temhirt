<?php

namespace App\Sms;

/**
 * SMS segment counting — the unit the SMS gateway actually bills.
 *
 * A "message" is what a principal composes and what `sms_messages`
 * stores one row of. A *segment* is what leaves the network and what
 * appears on the invoice. The two are only the same for short Latin
 * text, and this product is Amharic-first:
 *
 *   GSM-7  (Latin, the default alphabet)  160 chars, 153 when multipart
 *   UCS-2  (anything else, incl. Fidel)    70 chars,  67 when multipart
 *
 * The templates in App\Sms\Templates are worded to fit one segment with
 * typical names (SmsTemplatesTest holds them to it), but free text does
 * not: an announcement composed at the validator's ceiling (255-char
 * title + 500-char body) is twelve, and a multi-subject grade summary or
 * a long teacher note runs to two or more. That is why the billing caps
 * count what this returns rather than counting rows: a message cap
 * cannot bound a segment bill.
 *
 * Pure functions, no Laravel dependencies — same rule as Templates.
 */
final class Segments
{
    /** Single-segment payload sizes. */
    private const GSM_SINGLE = 160;

    private const UCS2_SINGLE = 70;

    /**
     * Multipart payload sizes. Concatenated SMS spends 6 bytes of each
     * segment on the UDH that tells the handset how to reassemble them,
     * which is why these are smaller than the single-segment sizes.
     */
    private const GSM_MULTI = 153;

    private const UCS2_MULTI = 67;

    /**
     * GSM 03.38 basic alphabet. A body made only of these characters
     * ships as GSM-7.
     *
     * The `\$` escape is load-bearing: PHP identifiers may contain bytes
     * above 0x7F, so an unescaped `$¥` parses as a variable and the const
     * fails to compile.
     */
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅå\u{0394}_\u{03A6}\u{0393}\u{039B}\u{03A9}\u{03A0}\u{03A8}\u{03A3}\u{0398}\u{039E}\u{00C6}æßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /**
     * GSM 03.38 extension table. These are still GSM-7 but each costs
     * *two* septets (an escape byte plus the character), so they count
     * double against the payload size.
     */
    private const GSM_EXTENDED = '^{}\\[~]|€';

    /**
     * Billed segments for one message body.
     *
     * An empty body still costs one segment — the gateway charges for
     * the attempt, and returning 0 would let a bug divide by zero
     * downstream.
     */
    public static function count(string $body): int
    {
        if ($body === '') {
            return 1;
        }

        $septets = self::gsmSeptets($body);

        if ($septets !== null) {
            return $septets <= self::GSM_SINGLE
                ? 1
                : (int) ceil($septets / self::GSM_MULTI);
        }

        // UCS-2. Characters outside the Basic Multilingual Plane (emoji)
        // are two UTF-16 code units and therefore cost two of the 70.
        $units = self::utf16Units($body);

        return $units <= self::UCS2_SINGLE
            ? 1
            : (int) ceil($units / self::UCS2_MULTI);
    }

    /** Total billed segments across many bodies. */
    public static function total(iterable $bodies): int
    {
        $sum = 0;
        foreach ($bodies as $body) {
            $sum += self::count((string) $body);
        }

        return $sum;
    }

    /** True when the body ships as GSM-7 rather than UCS-2. */
    public static function isGsm7(string $body): bool
    {
        return self::gsmSeptets($body) !== null;
    }

    /**
     * Septet cost of the body under GSM-7, or null if any character is
     * outside the GSM 03.38 tables (which forces the whole message to
     * UCS-2 — the encoding is chosen per message, not per character).
     */
    private static function gsmSeptets(string $body): ?int
    {
        $basic = self::charSet(self::GSM_BASIC);
        $extended = self::charSet(self::GSM_EXTENDED);

        $septets = 0;
        foreach (self::chars($body) as $ch) {
            if (isset($basic[$ch])) {
                $septets++;
            } elseif (isset($extended[$ch])) {
                $septets += 2;
            } else {
                return null;
            }
        }

        return $septets;
    }

    /** UTF-16 code units, which is what the UCS-2 payload is measured in. */
    private static function utf16Units(string $body): int
    {
        $units = 0;
        foreach (self::chars($body) as $ch) {
            // mb_ord is the code point; anything above the BMP is encoded
            // as a surrogate pair and so occupies two units.
            $units += (mb_ord($ch, 'UTF-8') ?: 0) > 0xFFFF ? 2 : 1;
        }

        return $units;
    }

    /** @return array<int,string> */
    private static function chars(string $s): array
    {
        return preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * char => true lookup for a table, memoized. Built once per table
     * rather than per message — count() runs on every send.
     *
     * @return array<string,true>
     */
    private static function charSet(string $table): array
    {
        static $cache = [];

        return $cache[$table] ??= array_fill_keys(self::chars($table), true);
    }
}

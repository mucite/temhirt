<?php

namespace App\Support;

use DateTime;
use DateTimeInterface;
use DateTimeZone;

/**
 * Wall-clock times for display, in the clock the reader actually uses.
 *
 * Amharic readers count hours from dawn, not midnight: 06:00 is
 * "ጠዋት 12:00", 09:00 is "ጠዋት 3:00", noon is "ከቀኑ 6:00", 21:00 is
 * "ማታ 3:00". A bare "09:00" in Amharic text is read as 3 PM by many
 * parents, so every time shown to an Amharic reader — UI labels and the
 * SMS bodies parents receive — goes through here. English keeps the
 * 24-hour "09:00" it has always used.
 *
 * The period word is required, not decoration: the Ethiopian hour
 * number alone repeats twice a day (3:00 is both 09:00 and 21:00).
 *
 * Storage and form inputs stay on the 24-hour clock; this is display only.
 */
final class EthiopianTime
{
    /**
     * @param  DateTimeInterface|string|null  $time  a DateTime (projected to
     *                                               Addis time) or an "H:i" string (already Addis wall time)
     */
    public static function format(DateTimeInterface|string|null $time, ?string $locale = null): string
    {
        if ($time === null || $time === '') {
            return '';
        }
        $locale ??= app()->getLocale();

        if ($time instanceof DateTimeInterface) {
            $local = new DateTime('@'.$time->getTimestamp());
            $local->setTimezone(new DateTimeZone('Africa/Addis_Ababa'));
            [$h, $m] = [(int) $local->format('G'), (int) $local->format('i')];
        } elseif (preg_match('/^(\d{1,2}):(\d{2})/', $time, $match)) {
            [$h, $m] = [(int) $match[1], (int) $match[2]];
        } else {
            return $time;
        }

        if ($locale !== 'am') {
            return sprintf('%02d:%02d', $h, $m);
        }

        return sprintf('%s %d:%02d', self::period($h), self::hour($h), $m);
    }

    /** Ethiopian hour number: 06→12, 07→1 … 12→6 … 18→12, 00→6. */
    public static function hour(int $h24): int
    {
        return (($h24 + 5) % 12) + 1;
    }

    /** Part of the day, which disambiguates the repeating hour number. */
    public static function period(int $h24): string
    {
        return match (true) {
            $h24 >= 6 && $h24 < 12 => 'ጠዋት',
            $h24 >= 12 && $h24 < 18 => 'ከቀኑ',
            // Evening splits: ምሽት for the hours after dusk, ማታ from 9 PM
            // on — "ማታ 3 ሰዓት" is how schools say the end of the SMS window.
            $h24 >= 18 && $h24 < 21 => 'ምሽት',
            $h24 >= 21 => 'ማታ',
            default => 'ሌሊት',
        };
    }
}

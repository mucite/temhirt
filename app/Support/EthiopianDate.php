<?php

namespace App\Support;

use Andegna\Constants;
use Andegna\DateTime as EthDateTime;
use Andegna\DateTimeFactory;
use Carbon\Carbon;
use DateTime;
use DateTimeInterface;
use DateTimeZone;

/**
 * Ethiopian (Ge'ez) calendar conversion + display, backed by the
 * battle-tested `andegna/calender` library so we don't carry our own
 * JDN math, leap-year handling, or month-name tables.
 *
 * Storage stays Gregorian (DB columns, ISO strings, Carbon instances).
 * The presentation layer always renders in EC — Ethiopia uses EC, regardless
 * of UI language. Only the *names* swap with locale:
 *   - 'am' → Amharic month/weekday names (Andegna's defaults)
 *   - 'en' → Latin transliteration (Meskerem, Tikimt, …)
 */
final class EthiopianDate
{
    /** Latin transliteration of EC months 1..13, used for the `en` locale. */
    private const MONTHS_EN = [
        1 => 'Meskerem', 'Tikimt',  'Hidar',  'Tahsas',
        'Tir',      'Yakatit', 'Magabit', 'Miyazya',
        'Genbot',   'Sene',    'Hamle',  'Nahase', 'Pagume',
    ];

    /** Latin transliteration of EC weekdays. Andegna's getDayOfWeek() returns
     *  1..7 with 1=Monday and 7=Sunday (ISO 8601). */
    private const WEEKDAYS_EN = [
        1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday',
        5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday',
    ];

    /**
     * Format a date for the given locale.
     *
     * Styles:
     *   - 'long'      → "ሚያዝያ 17, 2018"  / "Miyazya 17, 2018"
     *   - 'short'     → "17/8/2018"        / "17/8/2018"
     *   - 'date_time' → "17/8/2018, 14:32" / "17/8/2018, 14:32"
     *   - 'weekday'   → "ቅዳሜ፣ ሚያዝያ 17"   / "Saturday, Miyazya 17"
     *
     * For any other style string, it's treated as an Andegna/PHP date format
     * spec when locale is 'am', or applied with English transliteration for
     * `F`/`l` characters when locale is anything else.
     */
    public static function format(DateTimeInterface|string|null $date, string $style = 'short', ?string $locale = null): string
    {
        if ($date === null) {
            return '';
        }
        if (! $date instanceof DateTimeInterface) {
            $date = Carbon::parse($date);
        }
        $locale ??= app()->getLocale();

        // andegna/calender's DateTime constructor takes a Gregorian DateTime
        // and converts. Hand it a plain DateTime built from the same instant
        // so we don't depend on the Carbon ↔ DateTime relationship.
        //
        // Always project into Africa/Addis_Ababa for display. Stored
        // timestamps are UTC (Laravel's app timezone), and the entire
        // user-facing audience is in Ethiopia — without this, anything
        // formatted via ec_date showed three hours behind local wall time
        // (e.g. a scheduled SMS for 06:00 Addis read as "03:00" because
        // the cast returned UTC and we never reprojected it).
        $native = new DateTime('@'.$date->getTimestamp());
        $native->setTimezone(new DateTimeZone('Africa/Addis_Ababa'));
        $eth = new EthDateTime($native);

        // Refuse unknown styles loudly. Pre-fix, an unknown value
        // ('date', 'medium', whatever) silently fell through to the
        // `default => $style` branch on the Amharic path — Andegna
        // then parsed each character as a date-format token, producing
        // nonsense like "23ውደቀት30የምስራቅ አፍሪካ ሰዓት" when someone passed
        // 'date'. Throwing here makes the typo visible in dev / tests
        // instead of silently rendering gibberish in production.
        if (! in_array($style, ['long', 'short', 'date_time', 'weekday'], true)) {
            throw new \InvalidArgumentException("Unknown ec_date style: {$style}. Use one of: long, short, date_time, weekday.");
        }

        // Amharic: let Andegna do the whole format with its own textual day
        // and month names.
        if ($locale === 'am') {
            $spec = match ($style) {
                'long' => 'F j, Y',
                'short' => 'j/n/Y',
                'date_time' => 'j/n/Y',
                'weekday' => 'l፣ F j',
            };

            // Andegna prints the 24-hour clock; Amharic readers use the
            // Ethiopian one, so the time part comes from EthiopianTime.
            return $style === 'date_time'
                ? $eth->format($spec).'፣ '.EthiopianTime::format($native, 'am')
                : $eth->format($spec);
        }

        // Other locales (en/…): same EC numbers, with Latin transliteration
        // for month and weekday names. Built piecewise to avoid Andegna's
        // formatter parsing letters inside our substituted English words.
        $day = $eth->getDay();
        $monthNo = $eth->getMonth();
        $year = $eth->getYear();
        $monthEn = self::MONTHS_EN[$monthNo] ?? '';
        $wdayEn = self::WEEKDAYS_EN[$eth->getDayOfWeek()] ?? '';
        $time = $native->format('H:i');

        return match ($style) {
            'long' => "{$monthEn} {$day}, {$year}",
            'short' => "{$day}/{$monthNo}/{$year}",
            'date_time' => "{$day}/{$monthNo}/{$year}, {$time}",
            'weekday' => "{$wdayEn}, {$monthEn} {$day}",
        };
    }

    /**
     * Convert a Gregorian Y/M/D to Ethiopian [year, month, day]. Kept for
     * any caller that needs the raw triple (e.g. number-only display).
     *
     * @return array{0:int, 1:int, 2:int}
     */
    public static function fromGregorian(int $y, int $m, int $d): array
    {
        $eth = new EthDateTime(new DateTime(sprintf('%04d-%02d-%02d', $y, $m, $d)));

        return [$eth->getYear(), $eth->getMonth(), $eth->getDay()];
    }

    /**
     * Convert an Ethiopian Y/M/D to a Gregorian ISO `Y-m-d` string. Used by
     * forms that capture EC dates (e.g. announcement scheduling) so we can
     * still store everything as Gregorian in the database.
     */
    public static function toGregorianIso(int $ecYear, int $ecMonth, int $ecDay): string
    {
        $eth = DateTimeFactory::of($ecYear, $ecMonth, $ecDay);

        return $eth->toGregorian()->format('Y-m-d');
    }

    /** Returns the EC components for the given moment ('now' by default). */
    public static function nowEc(?DateTimeInterface $now = null): array
    {
        $now ??= new DateTime;
        $eth = new EthDateTime($now instanceof DateTime ? $now : new DateTime('@'.$now->getTimestamp()));

        return [$eth->getYear(), $eth->getMonth(), $eth->getDay(), $eth->isLeapYear()];
    }

    /**
     * EC month names indexed 1..13 in the requested locale ('am' or 'en').
     *
     * @return array<int,string>
     */
    public static function monthNames(string $locale = 'am'): array
    {
        return $locale === 'am'
            ? Constants::MONTHS_NAME
            : self::MONTHS_EN;
    }
}

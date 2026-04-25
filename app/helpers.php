<?php

use App\Support\EthiopianDate;

if (! function_exists('ec_date')) {
    /**
     * Format a date for display. Always returns the Ethiopian calendar — only
     * the month/weekday names swap with locale (Amharic vs Latin transliteration).
     *
     * Styles: 'long' | 'short' | 'date_time' | 'weekday'
     */
    function ec_date(DateTimeInterface|string|null $date, string $style = 'short', ?string $locale = null): string
    {
        return EthiopianDate::format($date, $style, $locale);
    }
}

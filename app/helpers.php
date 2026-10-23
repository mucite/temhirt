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

if (! function_exists('brand_icon')) {
    /**
     * URL of a favicon or app icon with its version appended.
     *
     * The CDN in front of the app caches these for hours under the bare
     * URL, so a redrawn icon would keep serving the old one. Bump the
     * version whenever an icon file changes; public/manifest.webmanifest,
     * public/offline.html and the precache list in public/sw.js carry the
     * same ?v= by hand and move with it.
     */
    function brand_icon(string $path): string
    {
        return $path.'?v=2';
    }
}

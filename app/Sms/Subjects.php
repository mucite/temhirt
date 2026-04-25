<?php

namespace App\Sms;

/**
 * Subject names — Amharic equivalents for the canonical English labels.
 * Mirrors src/lib/i18n/subjects.ts from the Next.js version.
 */
final class Subjects
{
    private const EN_TO_AM = [
        'Mathematics'         => 'ሒሳብ',
        'English'             => 'እንግሊዝኛ',
        'Science'             => 'ሳይንስ',
        'Amharic'             => 'አማርኛ',
        'Social Studies'      => 'ማህበራዊ ጥናት',
        'Art'                 => 'ስነ ጥበብ',
        'Physical Education'  => 'ስፖርት',
    ];

    public static function localize(string $subject, string $lang): string
    {
        if ($lang !== 'am') return $subject;
        return self::EN_TO_AM[$subject] ?? $subject;
    }
}

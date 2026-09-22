<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Titles and meta descriptions have to survive the SERP intact.
 *
 * Google renders roughly 600px of title and 920px of description and
 * truncates the rest with an ellipsis. Character counts are a proxy, but
 * a good one at these sizes. Before this guard the landing description
 * ran to 173 characters and the guide title to 80, so the two things
 * most worth reading — the price and the brand — were the two things
 * being cut off.
 *
 * These are upper bounds, not targets. A short description that reads
 * well beats a padded one that just fits.
 */
class MetaLengthTest extends TestCase
{
    private const MAX_TITLE = 60;

    private const MAX_DESCRIPTION = 158;

    /** Every indexable page, in both languages. */
    public static function pages(): array
    {
        return [
            'landing en' => ['/'],
            'landing am' => ['/am'],
            'guide en' => ['/school-sms-ethiopia'],
            'guide am' => ['/am/school-sms-ethiopia'],
            'mgmt en' => ['/school-management-system-ethiopia'],
            'mgmt am' => ['/am/school-management-system-ethiopia'],
            'attendance en' => ['/student-attendance-system-ethiopia'],
            'attendance am' => ['/am/student-attendance-system-ethiopia'],
            'terms' => ['/terms'],
            'privacy' => ['/privacy'],
            'dpa' => ['/dpa'],
        ];
    }

    #[DataProvider('pages')]
    public function test_title_and_description_fit_the_serp(string $url): void
    {
        $html = $this->get($url)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<title>(.+?)</title>~s', $html, "no <title> on {$url}");
        preg_match('~<title>(.+?)</title>~s', $html, $title);
        preg_match('~<meta name="description" content="([^"]*)"~', $html, $description);

        $titleText = html_entity_decode($title[1], ENT_QUOTES);
        $this->assertLessThanOrEqual(
            self::MAX_TITLE,
            mb_strlen($titleText),
            "title on {$url} is ".mb_strlen($titleText)." chars and will be truncated: {$titleText}",
        );

        $this->assertNotEmpty($description[1] ?? '', "no meta description on {$url}");
        $descriptionText = html_entity_decode($description[1], ENT_QUOTES);
        $this->assertLessThanOrEqual(
            self::MAX_DESCRIPTION,
            mb_strlen($descriptionText),
            "description on {$url} is ".mb_strlen($descriptionText)." chars and will be truncated: {$descriptionText}",
        );

        // A description that just echoes the title tells a searcher
        // nothing they didn't already read one line above.
        $this->assertNotSame(
            mb_strtolower($titleText),
            mb_strtolower($descriptionText),
            "description on {$url} merely repeats the title",
        );
    }
}

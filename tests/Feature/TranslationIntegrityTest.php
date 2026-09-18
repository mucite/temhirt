<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Structural guards on lang/*.json.
 *
 * These files are edited by hand and are long enough that nothing about
 * a bad edit is visible on review. Both checks below caught something
 * real the first time they ran.
 */
class TranslationIntegrityTest extends TestCase
{
    private const LOCALES = ['en', 'am'];

    /**
     * A repeated key is silently dropped: json_decode keeps the last one,
     * so every earlier definition is dead. lang/en.json had seven, and
     * anyone editing the first copy of "tch.invite" or
     * "auth.signup.section.school" would have seen no change on the page
     * and no error anywhere.
     */
    public function test_no_duplicate_keys(): void
    {
        foreach (self::LOCALES as $locale) {
            $path = base_path("lang/{$locale}.json");
            $keys = [];
            foreach (explode("\n", (string) file_get_contents($path)) as $line) {
                if (preg_match('~^\s*"((?:[^"\\\\]|\\\\.)*)"\s*:~', $line, $m) === 1) {
                    $keys[] = json_decode('"'.$m[1].'"');
                }
            }

            $duplicates = array_keys(array_filter(array_count_values($keys), fn ($n) => $n > 1));
            $this->assertSame([], $duplicates, "duplicate key(s) in lang/{$locale}.json: ".implode(', ', $duplicates));
        }
    }

    /**
     * The two files must describe the same product. A key present in one
     * and missing from the other renders as the raw key string to whoever
     * is reading in that language.
     */
    public function test_locales_define_the_same_keys(): void
    {
        $sets = [];
        foreach (self::LOCALES as $locale) {
            $sets[$locale] = json_decode((string) file_get_contents(base_path("lang/{$locale}.json")), true);
            $this->assertIsArray($sets[$locale], "lang/{$locale}.json is not valid JSON");
        }

        $this->assertSame([], array_keys(array_diff_key($sets['en'], $sets['am'])), 'keys in en.json missing from am.json');
        $this->assertSame([], array_keys(array_diff_key($sets['am'], $sets['en'])), 'keys in am.json missing from en.json');
    }

    /**
     * A placeholder that exists in one language but not the other means
     * one of them is quoting a hardcoded number where the other computes
     * it — exactly how the guide page's per-student price went stale in
     * both languages while :price beside it stayed correct.
     */
    public function test_placeholders_match_across_locales(): void
    {
        $en = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        $am = json_decode((string) file_get_contents(base_path('lang/am.json')), true);

        // Artisan command names collide with Laravel's placeholder syntax:
        // "schedule:run" in the English empty-state copy parses as :run.
        // It is inert today because nothing passes a `run` replacement,
        // but it would be substituted the moment something did — so it is
        // named here rather than silently pattern-matched away.
        $notPlaceholders = ['run'];

        $placeholders = function (string $text) use ($notPlaceholders): array {
            preg_match_all('~:([a-zA-Z][a-zA-Z0-9_]*)~', $text, $m);
            $found = array_values(array_diff(array_unique($m[1]), $notPlaceholders));
            sort($found);

            return $found;
        };

        foreach ($en as $key => $value) {
            if (! is_string($value) || ! isset($am[$key]) || ! is_string($am[$key])) {
                continue;
            }
            $this->assertSame(
                $placeholders($value),
                $placeholders($am[$key]),
                "placeholders differ between locales for '{$key}'",
            );
        }
    }
}

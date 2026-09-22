<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Reference pages for the category queries schools actually type —
 * "school management system Ethiopia", "student attendance system".
 *
 * Each page answers one query on its own URL, in both languages, with
 * the locale pinned by URL exactly like GuideController: a cookie-less
 * crawler must get the same language from a given URL every time.
 *
 * The copy lives in `topic.{key}.*` lang keys; PAGES only describes the
 * shape of each page so one view can render all of them. A section is
 * [lang key, kind, count]:
 *   prose → p1..pN paragraphs
 *   list  → iN.title / iN.desc pairs
 *   steps → stepN.title / stepN.desc, numbered
 *
 * These are deliberately few and substantive. Google's spam policies
 * treat many near-identical keyword pages (one per city, one per
 * synonym) as doorway pages; each entry here has to earn its URL with
 * content the others don't have.
 */
class TopicController extends Controller
{
    public const PAGES = [
        'school-management-system-ethiopia' => [
            'key' => 'mgmt',
            'sections' => [
                ['s1', 'prose', 2],
                ['s2', 'list', 8],
                ['s3', 'list', 5],
                ['s4', 'prose', 2],
                ['s5', 'list', 5],
                ['s6', 'prose', 2],
            ],
            'faq' => 5,
        ],
        'student-attendance-system-ethiopia' => [
            'key' => 'att',
            'sections' => [
                ['s1', 'prose', 2],
                ['s2', 'steps', 5],
                ['s3', 'list', 6],
                ['s4', 'list', 3],
                ['s5', 'prose', 1],
            ],
            'faq' => 5,
        ],
    ];

    public function show(Request $request, string $slug, string $locale)
    {
        abort_unless(isset(self::PAGES[$slug]), 404);
        app()->setLocale($locale);

        return response()
            ->view('marketing.topic', ['slug' => $slug, 'page' => self::PAGES[$slug]])
            ->header('Cache-Control', 'public, max-age=300, s-maxage=600, must-revalidate')
            ->header('Last-Modified', gmdate('D, d M Y H:i:s', max(array_map('filemtime', self::sources()))).' GMT');
    }

    /**
     * Files every topic page renders from — the sitemap's lastmod and the
     * Last-Modified header both come from their newest mtime.
     *
     * @return list<string>
     */
    public static function sources(): array
    {
        return [resource_path('views/marketing/topic.blade.php'), lang_path('en.json'), lang_path('am.json')];
    }
}

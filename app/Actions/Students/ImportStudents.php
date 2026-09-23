<?php

namespace App\Actions\Students;

use App\Models\School;
use App\Models\Student;
use App\Support\EthiopianPhone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bulk-import students from a CSV file into a single class.
 *
 * Returns a structured result the caller maps to a flash response:
 *
 *   ['ok' => true,  'created' => N, 'skipped' => [['line','name','reason'], …]]
 *   ['ok' => false, 'reason' => 'read_failed']
 *   ['ok' => false, 'reason' => 'missing_headers', 'cols' => ['parent_phone']]
 *   ['ok' => false, 'reason' => 'db_error', 'error' => '<exception message>']
 *
 * The action stays HTTP-agnostic: no Request, no abort(), no flash. It
 * accepts a path, returns data. The controller does request validation
 * + auth + lang-key mapping.
 *
 * Why an action class (vs. a service): one job, one entry point, no
 * accumulated state. A service would tempt callers to add neighbour
 * methods over time; an action is by-construction single-purpose.
 */
class ImportStudents
{
    /**
     * Common header aliases. Principals come from existing rosters with
     * unpredictable column names (Excel templates, prior LMS exports);
     * accepting the most common variants saves them a manual rename
     * pass that would otherwise abort the whole upload.
     */
    private const HEADER_ALIASES = [
        'student_name' => 'name', 'student name' => 'name',
        'full_name' => 'name', 'full name' => 'name',
        'parent name' => 'parent_name', 'guardian' => 'parent_name',
        'guardian_name' => 'parent_name', 'mother_name' => 'parent_name',
        'father_name' => 'parent_name',
        'parent phone' => 'parent_phone', 'phone' => 'parent_phone',
        'mobile' => 'parent_phone', 'parent_mobile' => 'parent_phone',
        'parent number' => 'parent_phone',
        'language' => 'parent_language', 'lang' => 'parent_language',
        'guardian name' => 'parent_name', 'mother name' => 'parent_name',
        'father name' => 'parent_name',
        'guardian phone' => 'parent_phone', 'guardian_phone' => 'parent_phone',
        'mother phone' => 'parent_phone', 'mother_phone' => 'parent_phone',
        'father phone' => 'parent_phone', 'father_phone' => 'parent_phone',
        'phone number' => 'parent_phone',
        // Amharic rosters — the public guide tells principals these work.
        'ስም' => 'name', 'የተማሪ ስም' => 'name', 'የተማሪው ስም' => 'name', 'ሙሉ ስም' => 'name',
        'የወላጅ ስም' => 'parent_name', 'የአሳዳጊ ስም' => 'parent_name',
        'የእናት ስም' => 'parent_name', 'የአባት ስም' => 'parent_name',
        'ወላጅ' => 'parent_name', 'አሳዳጊ' => 'parent_name',
        'ስልክ' => 'parent_phone', 'ስልክ ቁጥር' => 'parent_phone', 'ሞባይል' => 'parent_phone',
        'የወላጅ ስልክ' => 'parent_phone', 'የአሳዳጊ ስልክ' => 'parent_phone',
        'የእናት ስልክ' => 'parent_phone', 'የአባት ስልክ' => 'parent_phone',
        'ቋንቋ' => 'parent_language',
    ];

    /**
     * Language cell values beyond the canonical `am` / `en`.
     */
    private const LANGUAGE_ALIASES = [
        'amharic' => 'am', 'አማርኛ' => 'am',
        'english' => 'en', 'እንግሊዝኛ' => 'en',
    ];

    private const REQUIRED_HEADERS = ['name', 'parent_name', 'parent_phone'];

    /**
     * @return array{ok:true,created:int,skipped:array<int,array{line:int|string,name:string,reason:string}>}
     *                                                                                                        |array{ok:false,reason:string,cols?:array<int,string>,error?:string}
     */
    public function __invoke(School $school, string $classId, string $csvPath): array
    {
        $raw = @file_get_contents($csvPath);
        if ($raw === false) {
            return ['ok' => false, 'reason' => 'read_failed'];
        }

        // Strip UTF-8 BOM Excel adds when "Save as CSV UTF-8".
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        // Some macOS Excel builds save "CSV" as UTF-16 silently — convert
        // up-front so str_getcsv doesn't see embedded NULs and choke.
        if (str_contains(substr($raw, 0, 64), "\x00")) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-16');
        }
        // Old-Mac \r-only line endings still show up in ancient exports.
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        // Excel's "CSV UTF-8" — the only Excel export that keeps Fidel
        // intact — prefixes a BOM, which would glue onto the first header.
        $raw = preg_replace('/^\x{FEFF}/u', '', $raw) ?? $raw;

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);

        $headers = array_map(
            fn ($h) => self::sanitizeCell($h, lower: true),
            str_getcsv(fgets($fh) ?: '')
        );
        $headers = array_map(fn ($h) => self::HEADER_ALIASES[$h] ?? $h, $headers);

        $missing = array_diff(self::REQUIRED_HEADERS, $headers);
        if ($missing) {
            fclose($fh);

            return ['ok' => false, 'reason' => 'missing_headers', 'cols' => array_values($missing)];
        }

        $created = 0;
        $skipped = [];
        $line = 1; // header was line 1

        // Active-roster cap: compute remaining slots once, decrement
        // per create/reactivate, skip the rest with a clear reason.
        // Counted up front so a 1000-row CSV doesn't run a count() per row.
        $remainingSlots = max(0, School::STUDENT_CAP - $school->activeStudentCount());

        // Pre-fetch every existing (name, parent_phone) for this school
        // once; per-row dedupe is then an in-memory map lookup, not a
        // SELECT per row. STUDENT_CAP is bounded (~800/school) so this
        // collection comfortably fits in memory.
        $existingByKey = Student::where('school_id', $school->id)
            ->get(['id', 'name', 'parent_phone', 'is_active'])
            ->keyBy(fn ($s) => mb_strtolower($s->name).'|'.$s->parent_phone);

        $toInsert = [];
        $toInsertMeta = []; // [uuid => ['line', 'name']] — for post-write skip reporting
        $toReactivate = [];
        $seenKeys = [];     // de-dupe within a single CSV (line 7 == line 12)

        while (($r = fgetcsv($fh)) !== false) {
            $line++;
            $r = array_map(fn ($v) => self::sanitizeCell((string) $v), $r);

            if (count($r) === 1 && $r[0] === '') {
                continue; // blank line
            }

            // array_combine throws ValueError on size mismatch since PHP 8.
            // array_pad above keeps the row length aligned to the header
            // count, but a malformed row (extra cells beyond headers)
            // still trips it — catch and surface as a skipped row rather
            // than letting the whole import die.
            try {
                $row = array_combine($headers, array_pad($r, count($headers), ''));
            } catch (\ValueError) {
                $skipped[] = ['line' => $line, 'name' => '?', 'reason' => __('stu.import.error.malformed')];

                continue;
            }

            $name = (string) ($row['name'] ?? '');
            $parentName = (string) ($row['parent_name'] ?? '');
            $rawPhone = (string) ($row['parent_phone'] ?? '');
            $parentPhone = EthiopianPhone::normalize($rawPhone);

            if (! $name) {
                $skipped[] = ['line' => $line, 'name' => '?', 'reason' => __('stu.import.error.noName')];

                continue;
            }
            if (! $parentName) {
                $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.noParentName')];

                continue;
            }
            if (! $parentPhone) {
                $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.badPhone', ['phone' => $rawPhone ?: '(empty)'])];

                continue;
            }

            // Same school + same name + same parent_phone = same kid.
            // Phone alone isn't unique (siblings share a parent); name
            // alone repeats. Together they're a stable identity.
            $key = mb_strtolower($name).'|'.$parentPhone;
            if (isset($seenKeys[$key])) {
                $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.duplicate')];

                continue;
            }

            if (isset($existingByKey[$key])) {
                $existing = $existingByKey[$key];
                if (! $existing->is_active) {
                    if ($remainingSlots <= 0) {
                        $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.capReached', ['cap' => School::STUDENT_CAP])];

                        continue;
                    }
                    $toReactivate[] = [
                        'id' => $existing->id,
                        'class_id' => $classId,
                        'parent_name' => $parentName,
                    ];
                    $seenKeys[$key] = true;
                    $created++;
                    $remainingSlots--;

                    continue;
                }
                $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.duplicate')];

                continue;
            }

            if ($remainingSlots <= 0) {
                $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.capReached', ['cap' => School::STUDENT_CAP])];

                continue;
            }

            $lang = strtolower((string) ($row['parent_language'] ?? 'am'));
            $lang = self::LANGUAGE_ALIASES[$lang] ?? $lang;
            if (! in_array($lang, ['am', 'en'], true)) {
                $lang = 'am';
            }

            $uuid = (string) Str::uuid();
            $toInsert[] = [
                'id' => $uuid,
                'school_id' => $school->id,
                'class_id' => $classId,
                'name' => $name,
                'parent_name' => $parentName,
                'parent_phone' => $parentPhone,
                'parent_language' => $lang,
                'tuition_overdue' => false,
                'is_active' => true,
                'created_at' => now(),
            ];
            $toInsertMeta[$uuid] = ['line' => $line, 'name' => $name];
            $seenKeys[$key] = true;
            $created++;
            $remainingSlots--;
        }
        fclose($fh);

        // Batch writes in chunks of 500 to stay under MySQL's
        // max_allowed_packet and the practical prepared-statement limit.
        // insertOrIgnore closes the TOCTOU window between the pre-fetch
        // and the write: a competing import of the same (name, phone)
        // gets refused by the unique constraint without aborting the chunk.
        try {
            DB::transaction(function () use ($toInsert, $toReactivate) {
                foreach (array_chunk($toInsert, 500) as $chunk) {
                    Student::insertOrIgnore($chunk);
                }
                // Reactivations have per-row class_id + parent_name, so
                // they can't collapse into a single bulk update. They're
                // rare (only re-imports of soft-deleted rosters), so the
                // per-row UPDATE is fine.
                foreach ($toReactivate as $r) {
                    Student::where('id', $r['id'])->update([
                        'is_active' => true,
                        'class_id' => $r['class_id'],
                        'parent_name' => $r['parent_name'],
                    ]);
                }
            });
        } catch (\Throwable $e) {
            return ['ok' => false, 'reason' => 'db_error', 'error' => $e->getMessage()];
        }

        // Reconcile inserts: any UUID we generated that isn't present
        // in the table now lost the race against the unique constraint.
        // Mark those as skipped so the final count is accurate.
        if (! empty($toInsert)) {
            $insertedIds = Student::whereIn('id', array_column($toInsert, 'id'))
                ->pluck('id')
                ->flip();
            foreach ($toInsert as $row) {
                if (! isset($insertedIds[$row['id']])) {
                    $meta = $toInsertMeta[$row['id']] ?? ['line' => '?', 'name' => $row['name']];
                    $skipped[] = $meta + ['reason' => __('stu.import.error.duplicate')];
                    $created--;
                }
            }
        }

        return ['ok' => true, 'created' => $created, 'skipped' => $skipped];
    }

    /**
     * Strip the noise CSV cells pick up from Excel:
     *   - Unicode whitespace (incl. non-breaking U+00A0)
     *   - Leading apostrophe Excel inserts to force text formatting
     *     on cells that begin with 0 (`'0911000111`)
     *   - Smart quotes wrapping the whole value
     */
    private static function sanitizeCell(string $v, bool $lower = false): string
    {
        $v = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $v) ?? $v;
        $v = ltrim($v, "'");
        $v = preg_replace('/^["\x{201C}\x{201D}](.*)["\x{201C}\x{201D}]$/u', '$1', $v) ?? $v;

        return $lower ? strtolower($v) : $v;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Attendance;
use App\Models\Grade;
use App\Models\SmsMessage;
use App\Support\EthiopianPhone;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StudentsController extends Controller
{
    public function index(Request $request)
    {
        $me     = $request->attributes->get('me');
        $active = $request->attributes->get('activeClass');

        $rosterQ = Student::with('class_')
            ->where('school_id', $me->school_id)
            ->where('is_active', true);

        // Strict scope when a class is active.
        if ($active) {
            $rosterQ->where('class_id', $active->id);
        } elseif (! $me->isPrincipal()) {
            $rosterQ->whereIn('class_id', $me->classes()->pluck('classes.id'));
        }

        $students = $rosterQ->orderBy('name')->get();
        $classes  = $request->attributes->get('availableClasses');

        return view('students.index', [
            'students'     => $students,
            'classes'      => $classes,
            'isPrincipal'  => $me->isPrincipal(),
            'initialFilter'=> $request->query('filter'),
            'initialClass' => $request->query('class', $active?->id),
        ]);
    }

    public function show(Request $request, string $student)
    {
        $me = $request->attributes->get('me');
        $profile = Student::with('class_')->where('id', $student)
            ->where('school_id', $me->school_id)->firstOrFail();

        // Permission to send a parent note: principals, plus any teacher
        // assigned to this student's class (homeroom or subject).
        $canSendNote = $me->isPrincipal()
            || $me->classes()->where('classes.id', $profile->class_id)->exists();

        $grades     = Grade::where('student_id', $student)->orderByDesc('created_at')->limit(50)->get();
        $attendance = Attendance::where('student_id', $student)->orderByDesc('date')->limit(60)->get();
        // Tenant-scoped: only this school's SMS. The OR group must be wrapped
        // so school_id stays AND-ed across both branches — without the
        // closure the orWhere would leak SMS from any school that shares
        // this parent's phone number.
        $sms = SmsMessage::with('sender')
            ->where('school_id', $me->school_id)
            ->where(function ($q) use ($student, $profile) {
                $q->where('related_id', $student)
                  ->orWhere('recipient_phone', $profile->parent_phone);
            })
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        return view('students.show', compact('profile', 'grades', 'attendance', 'sms', 'canSendNote'));
    }

    public function store(Request $request, SmsService $sms)
    {
        // Normalize the phone before validation so the form accepts any
        // reasonable Ethiopian shape (0911..., 911..., +251 911...).
        if ($raw = $request->input('parent_phone')) {
            $normalized = EthiopianPhone::normalize($raw);
            if ($normalized) $request->merge(['parent_phone' => $normalized]);
        }

        $data = $request->validate([
            'name'             => 'required|string|min:2|max:100',
            'parent_name'      => 'required|string|min:2|max:100',
            'parent_phone'     => 'required|regex:/^0\d{9}$/',
            'class_id'         => 'required|string',
            'parent_language'  => 'nullable|in:am,en',
        ]);

        $me = $request->attributes->get('me');

        // Class must belong to this school. Teachers also need access to it.
        $classOk = SchoolClass::where('id', $data['class_id'])
            ->where('school_id', $me->school_id)->exists();
        if (! $classOk) abort(403);
        if (! $me->isPrincipal() && ! $me->classes()->where('classes.id', $data['class_id'])->exists()) {
            abort(403);
        }

        // Duplicate guard — same as the import flow. Re-activate soft-deleted
        // matches instead of erroring, so accidentally-removed kids come back.
        $existing = Student::where('school_id', $me->school_id)
            ->where('name', $data['name'])
            ->where('parent_phone', $data['parent_phone'])
            ->first();
        if ($existing) {
            if (! $existing->is_active) {
                // Reactivation counts toward the active cap.
                if ($me->school->isAtStudentCap()) {
                    return back()
                        ->with('error', __('stu.toast.capReached', ['cap' => \App\Models\School::STUDENT_CAP]))
                        ->withInput();
                }
                $existing->update([
                    'is_active'   => true,
                    'class_id'    => $data['class_id'],
                    'parent_name' => $data['parent_name'],
                ]);
                return back()->with('toast', __('stu.toast.added', ['name' => $data['name']]));
            }
            return back()
                ->with('error', __('stu.toast.duplicate', ['name' => $data['name']]))
                ->withInput();
        }

        // Active-roster cap. Sized to the largest school we onboard on this
        // shared-hosting plan; raising it means revisiting attendance/grades
        // /SMS volume against the host quota.
        if ($me->school->isAtStudentCap()) {
            return back()
                ->with('error', __('stu.toast.capReached', ['cap' => \App\Models\School::STUDENT_CAP]))
                ->withInput();
        }

        $id = (string) Str::uuid();
        Student::create(array_merge($data, [
            'id'              => $id,
            'school_id'       => $me->school_id,
            'parent_language' => $data['parent_language'] ?? 'am',
            'is_active'       => true,
        ]));

        $sms->send(
            $me->school_id,
            $data['parent_name'],
            $data['parent_phone'],
            'welcome_new_student',
            [
                'childName'   => $data['name'],
                'schoolName'  => $me->school->name,
                'schoolPhone' => $me->school->phone,
            ],
            $data['parent_language'] ?? 'am',
            $id,
            $me->id,
        );

        return back()->with('toast', __('stu.toast.added', ['name' => $data['name']]));
    }

    public function update(Request $request, string $student)
    {
        // Normalize phone before validation, same as store().
        if ($raw = $request->input('parent_phone')) {
            $normalized = EthiopianPhone::normalize($raw);
            if ($normalized) $request->merge(['parent_phone' => $normalized]);
        }

        $data = $request->validate([
            'name'             => 'sometimes|string|min:2|max:100',
            'parent_name'      => 'sometimes|string|min:2|max:100',
            'parent_phone'     => 'sometimes|regex:/^0\d{9}$/',
            'class_id'         => 'sometimes|string',
            'parent_language'  => 'sometimes|in:am,en',
        ]);

        $me = $request->attributes->get('me');

        // The student must belong to this school. firstOrFail covers
        // "doesn't exist" and "belongs to another school" identically.
        $row = Student::where('id', $student)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        // If reassigning a class, verify the target class belongs to this
        // school too — without this a principal of school A could move a
        // student into school B's class.
        if (! empty($data['class_id']) && $data['class_id'] !== $row->class_id) {
            $classOk = SchoolClass::where('id', $data['class_id'])
                ->where('school_id', $me->school_id)
                ->exists();
            if (! $classOk) abort(403);
        }

        $row->update($data);
        return back()->with('toast', __('stu.toast.updated'));
    }

    public function destroy(Request $request, string $student)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) abort(403);

        $row = Student::where('id', $student)->where('school_id', $me->school_id)->firstOrFail();
        $row->update(['is_active' => false]);
        return back()->with('toast', __('stu.toast.removed', ['name' => $row->name]));
    }

    /**
     * Send a free-text note from a teacher to one student's parent. Open to:
     *   - principals (always)
     *   - any teacher assigned to the student's class (primary or subject)
     *
     * Length cap: 200 chars. Amharic is UCS-2 (~70 chars/segment, 67 in
     * multi-part) so 200 chars = 3 SMS segments worst case — enough for a
     * meaningful note, low enough to keep the SMS bill predictable.
     */
    public function sendNote(Request $request, string $student, SmsService $sms)
    {
        $me = $request->attributes->get('me');

        $profile = Student::where('id', $student)
            ->where('school_id', $me->school_id)
            ->where('is_active', true)
            ->firstOrFail();

        // Authorization: principal OR teacher assigned to this student's class
        // (any role on teacher_classes — homeroom or subject teacher).
        if (! $me->isPrincipal()) {
            $isAssigned = $me->classes()
                ->where('classes.id', $profile->class_id)
                ->exists();
            if (! $isAssigned) abort(403);
        }

        $data = $request->validate([
            'message' => 'required|string|min:3|max:200',
        ]);

        // Strip control chars + collapse internal whitespace so a sloppy
        // copy-paste from a chat app doesn't blow up segment count.
        $msg = trim(preg_replace('/\s+/u', ' ', $data['message']));
        if ($msg === '') {
            return back()->with('error', __('stu.note.empty'));
        }

        $result = $sms->send(
            $me->school_id,
            $profile->parent_name,
            $profile->parent_phone,
            'teacher_note_to_parent',
            [
                'childName'   => $profile->name,
                'message'     => $msg,
                'teacherName' => $me->name,
                'schoolName'  => $me->school->name,
            ],
            $profile->parent_language ?? 'am',
            $profile->id,
            $me->id,
        );

        if (! $result['ok']) {
            return back()->with('error', __('stu.note.failed', ['error' => $result['error'] ?? '']));
        }
        return back()->with('toast', __('stu.note.sent', ['parent' => $profile->parent_name]));
    }

    public function showImport(Request $request)
    {
        return view('students.import', [
            'classes' => $request->attributes->get('availableClasses'),
        ]);
    }

    public function import(Request $request)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:4096',
            'class_id' => 'required|string',
        ]);
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) abort(403);

        // Verify the chosen class actually belongs to this school.
        $classOk = SchoolClass::where('id', $request->input('class_id'))
            ->where('school_id', $me->school_id)
            ->exists();
        if (! $classOk) abort(403);

        $path = $request->file('csv_file')->getPathname();
        $raw = file_get_contents($path);
        if ($raw === false) {
            return back()->with('toast', __('stu.import.toast.readFailed'));
        }

        // Strip UTF-8 BOM Excel adds when "Save as CSV UTF-8".
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);

        // If Excel saved as UTF-16 (the silent default for "Save as CSV"
        // on some macOS Excel builds), convert to UTF-8 so str_getcsv works.
        if (str_contains(substr($raw, 0, 64), "\x00")) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-16');
        }

        // Normalize line endings so fgetcsv/SplFileObject doesn't choke on
        // old-Mac \r-only files exported from very old Excel.
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        // Parse via in-memory stream — keeps the rest of the code identical
        // to a real file handle but means we control encoding/BOM up-front.
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);

        $headers = array_map(
            fn ($h) => self::sanitizeCell($h, lower: true),
            str_getcsv(fgets($fh) ?: '')
        );

        // Common header aliases — accept variations principals are likely to
        // have in their existing rosters.
        $aliases = [
            'student_name' => 'name', 'student name' => 'name', 'full_name' => 'name', 'full name' => 'name',
            'parent name' => 'parent_name', 'guardian' => 'parent_name', 'guardian_name' => 'parent_name', 'mother_name' => 'parent_name', 'father_name' => 'parent_name',
            'parent phone' => 'parent_phone', 'phone' => 'parent_phone', 'mobile' => 'parent_phone', 'parent_mobile' => 'parent_phone', 'parent number' => 'parent_phone',
            'language' => 'parent_language', 'lang' => 'parent_language',
        ];
        $headers = array_map(fn ($h) => $aliases[$h] ?? $h, $headers);

        $required = ['name', 'parent_name', 'parent_phone'];
        $missing = array_diff($required, $headers);
        if ($missing) {
            fclose($fh);
            return back()->with('toast', __('stu.import.toast.missingHeaders', [
                'cols' => implode(', ', $missing),
            ]));
        }

        $created = 0;
        $skipped = []; // [['line' => 5, 'name' => 'Abel', 'reason' => 'invalid phone'], ...]
        $line = 1; // header was line 1
        // Active-roster cap: compute remaining slots once, decrement per
        // create/reactivate row, skip the rest with a clear reason. Counted
        // up front so a 1000-row CSV doesn't run a count() per row.
        $remainingSlots = max(
            0,
            \App\Models\School::STUDENT_CAP - $me->school->activeStudentCount()
        );
        while (($r = fgetcsv($fh)) !== false) {
            $line++;
            // Strip leading apostrophe that Excel adds to text-formatted cells
            // ('0911000111 in a cell becomes "'0911000111" in the CSV).
            $r = array_map(fn ($v) => self::sanitizeCell((string) $v), $r);

            if (count($r) === 1 && $r[0] === '') continue; // blank line

            $row = @array_combine($headers, array_pad($r, count($headers), ''));
            if ($row === false) {
                $skipped[] = ['line' => $line, 'name' => '?', 'reason' => __('stu.import.error.malformed')];
                continue;
            }

            $name        = (string) ($row['name'] ?? '');
            $parentName  = (string) ($row['parent_name'] ?? '');
            $rawPhone    = (string) ($row['parent_phone'] ?? '');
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

            // Duplicate check: same school, same name + parent_phone = same kid.
            // Phone alone isn't unique (siblings share a parent), name alone
            // isn't either ("Abel" repeats). Together they're a stable identity.
            $existing = Student::where('school_id', $me->school_id)
                ->where('name', $name)
                ->where('parent_phone', $parentPhone)
                ->first();
            if ($existing) {
                // If the student was previously soft-deleted, re-activate them
                // and move them to the chosen class. Otherwise just skip.
                if (! $existing->is_active) {
                    if ($remainingSlots <= 0) {
                        $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.capReached', ['cap' => \App\Models\School::STUDENT_CAP])];
                        continue;
                    }
                    $existing->update([
                        'is_active'  => true,
                        'class_id'   => $request->input('class_id'),
                        'parent_name'=> $parentName,
                    ]);
                    $created++;
                    $remainingSlots--;
                    continue;
                }
                $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.duplicate')];
                continue;
            }

            if ($remainingSlots <= 0) {
                $skipped[] = ['line' => $line, 'name' => $name, 'reason' => __('stu.import.error.capReached', ['cap' => \App\Models\School::STUDENT_CAP])];
                continue;
            }

            $lang = strtolower((string) ($row['parent_language'] ?? 'am'));
            if (! in_array($lang, ['am', 'en'], true)) $lang = 'am';

            try {
                Student::create([
                    'id'              => (string) Str::uuid(),
                    'school_id'       => $me->school_id,
                    'class_id'        => $request->input('class_id'),
                    'name'            => $name,
                    'parent_name'     => $parentName,
                    'parent_phone'    => $parentPhone,
                    'parent_language' => $lang,
                    'is_active'       => true,
                ]);
                $created++;
                $remainingSlots--;
            } catch (\Throwable $e) {
                $skipped[] = ['line' => $line, 'name' => $name, 'reason' => 'DB: '.$e->getMessage()];
            }
        }
        fclose($fh);

        return back()
            ->with('toast', __('stu.import.toast.done', [
                'created' => $created,
                'skipped' => count($skipped),
            ]))
            ->with('importSkipped', $skipped);
    }

    /**
     * Clean a CSV cell value of common Excel artifacts:
     *   - Unicode whitespace (incl. non-breaking U+00A0)
     *   - Leading apostrophe Excel inserts to force text formatting on cells
     *     starting with 0 (e.g. `'0911000111`)
     *   - Smart quotes wrapped around the whole value
     */
    private static function sanitizeCell(string $v, bool $lower = false): string
    {
        $v = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $v) ?? $v;
        $v = ltrim($v, "'");
        $v = preg_replace('/^["\x{201C}\x{201D}](.*)["\x{201C}\x{201D}]$/u', '$1', $v) ?? $v;
        return $lower ? strtolower($v) : $v;
    }

    /** Download a starter CSV with the right headers + one example row. */
    public function importTemplate()
    {
        $csv  = "name,parent_name,parent_phone,parent_language\n";
        $csv .= "Abel Bekele,Bekele Tadesse,0911000111,am\n";
        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="temhirt-students-template.csv"',
        ]);
    }

    /**
     * Toggle the tuition_overdue flag on one student. Optional note lets
     * the principal record context the SMS template can echo back to the
     * parent ("Term 1 + Term 2", "see receipt"). Principal-only because
     * teachers don't drive payments.
     */
    public function setTuition(Request $request, string $student)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) abort(403);

        $data = $request->validate([
            'overdue' => 'required|boolean',
            'note'    => 'nullable|string|max:200',
        ]);

        $row = Student::where('id', $student)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        $row->update([
            'tuition_overdue' => (bool) $data['overdue'],
            // Clear the note when marking as cleared — stale context
            // following a paid student is misleading. Keep the note when
            // marking overdue so the principal can update it.
            'tuition_note'    => $data['overdue'] ? ($data['note'] ?? null) : null,
        ]);

        return back()->with('toast', $data['overdue']
            ? __('stu.tuition.toast.marked',  ['name' => $row->name])
            : __('stu.tuition.toast.cleared', ['name' => $row->name]));
    }

    /**
     * Send the tuition.overdue SMS template to a single student's parent.
     * Only fires if the student is currently flagged overdue — guards the
     * principal from accidentally messaging a paid-up parent. Per-row
     * throttle (10/min) prevents accidental click-storms.
     */
    public function sendTuitionReminder(Request $request, string $student, SmsService $sms)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) abort(403);

        $row = Student::where('id', $student)
            ->where('school_id', $me->school_id)
            ->where('is_active', true)
            ->firstOrFail();

        if (! $row->tuition_overdue) {
            return back()->with('error', __('stu.tuition.notOverdue'));
        }

        $result = $sms->send(
            $me->school_id,
            $row->parent_name,
            $row->parent_phone,
            'tuition_overdue',
            [
                'childName'   => $row->name,
                'note'        => $row->tuition_note ?? '',
                'schoolPhone' => $me->school->phone ?? '',
                'schoolName'  => $me->school->name,
            ],
            $row->parent_language ?? 'am',
            $row->id,
            $me->id,
        );

        if (! $result['ok']) {
            return back()->with('error', __('stu.tuition.toast.sendFailed', ['error' => $result['error'] ?? '']));
        }
        return back()->with('toast', __('stu.tuition.toast.reminderSent', ['parent' => $row->parent_name]));
    }

    /**
     * Send tuition reminders to every overdue parent in a class (or in
     * the whole school when no class is selected). Iterates with the
     * same SmsService.send() the per-student route uses, so quiet-hours
     * + billing gates apply uniformly. Returns a count for the toast.
     */
    public function sendTuitionRemindersBulk(Request $request, SmsService $sms)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) abort(403);

        $q = Student::where('school_id', $me->school_id)
            ->where('is_active', true)
            ->where('tuition_overdue', true);

        if ($classId = $request->input('class_id')) {
            $q->where('class_id', $classId);
        }

        $rows = $q->get();
        if ($rows->isEmpty()) {
            return back()->with('toast', __('stu.tuition.toast.noneOverdue'));
        }

        $sent = 0; $failed = 0;
        foreach ($rows as $row) {
            $r = $sms->send(
                $me->school_id,
                $row->parent_name,
                $row->parent_phone,
                'tuition_overdue',
                [
                    'childName'   => $row->name,
                    'note'        => $row->tuition_note ?? '',
                    'schoolPhone' => $me->school->phone ?? '',
                    'schoolName'  => $me->school->name,
                ],
                $row->parent_language ?? 'am',
                $row->id,
                $me->id,
            );
            $r['ok'] ? $sent++ : $failed++;
        }

        return back()->with('toast', __('stu.tuition.toast.bulkSent', [
            'sent'   => $sent,
            'failed' => $failed,
        ]));
    }
}

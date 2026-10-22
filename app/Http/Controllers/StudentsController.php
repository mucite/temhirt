<?php

namespace App\Http\Controllers;

use App\Actions\Students\ImportStudents;
use App\Http\Requests\StudentStoreRequest;
use App\Http\Requests\StudentUpdateRequest;
use App\Jobs\SendPerRecipientSms;
use App\Models\Attendance;
use App\Models\Grade;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Models\TuitionPeriod;
use App\Services\SmsService;
use App\Sms\Templates;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StudentsController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->attributes->get('me');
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
        $classes = $request->attributes->get('availableClasses');

        // Cooldown decoration: when was the last fee SMS sent to each
        // overdue student's parent? The fee template carries a 24h
        // cooldown (Templates::COOLDOWN_MINUTES_BY_TYPE['fee']) — re-
        // sending within that window has the gateway silently skip
        // the row, which from the principal's seat looks like nothing
        // happened. Decorate the rows here so the view can render
        // "Reminded Xh ago" and the bulk button can be honest about
        // how many recipients are still cooldown-eligible.
        $overdueIds = $students->where('tuition_overdue', true)->pluck('id');
        $cooldownAtById = collect();
        if ($overdueIds->isNotEmpty()) {
            $cooldownStart = now()->subMinutes(Templates::cooldownMinutesFor('fee'));
            $cooldownAtById = SmsMessage::where('school_id', $me->school_id)
                ->where('type', 'fee')
                ->whereIn('related_id', $overdueIds)
                ->whereIn('status', ['sent', 'delivered', 'pending', 'scheduled'])
                ->where('created_at', '>=', $cooldownStart)
                ->selectRaw('related_id, MAX(created_at) as last_at')
                ->groupBy('related_id')
                ->pluck('last_at', 'related_id');
        }
        foreach ($students as $s) {
            // setAttribute lets us decorate without declaring a column
            // on the model — same pattern the dashboard uses for
            // monthly_sms_used / lifecycle on School rows.
            $s->setAttribute('fee_reminded_at', $cooldownAtById[$s->id] ?? null);
        }
        $remindableOverdueCount = $students->where('tuition_overdue', true)
            ->whereNull('fee_reminded_at')
            ->count();

        // Period count per student — drives the "Tuition overdue · 3
        // periods" badge on each row, replacing the binary "Overdue"
        // badge. One GROUP BY query batched across the whole roster,
        // then a setAttribute on each student.
        $periodCountById = $overdueIds->isEmpty() ? collect() : TuitionPeriod::query()
            ->whereIn('student_id', $overdueIds)
            ->whereNull('cleared_at')
            ->selectRaw('student_id, count(*) as c')
            ->groupBy('student_id')
            ->pluck('c', 'student_id');
        foreach ($students as $s) {
            $s->setAttribute('overdue_period_count', (int) ($periodCountById[$s->id] ?? 0));
        }

        return view('students.index', [
            'students' => $students,
            'classes' => $classes,
            'isPrincipal' => $me->isPrincipal(),
            'initialFilter' => $request->query('filter'),
            'initialClass' => $request->query('class', $active?->id),
            'remindableOverdueCount' => $remindableOverdueCount,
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

        $grades = Grade::where('student_id', $student)->orderByDesc('created_at')->limit(50)->get();
        $attendance = Attendance::where('student_id', $student)->orderByDesc('date')->limit(60)->get();
        // Tenant-scoped: only this school's SMS. The OR group must be wrapped
        // so school_id stays AND-ed across both branches — without the
        // closure the orWhere would leak SMS from any school that shares
        // this parent's phone number.
        //
        // Sibling-leak fix: phone-only matching is restricted to rows with
        // NULL related_id. A note/grade/tuition reminder for sibling A
        // carries related_id=A; without the whereNull guard it would also
        // appear on sibling B's audit because they share parent_phone. All
        // student-targeted templates set related_id, so dropping untargeted
        // phone matches into the OR group is the correct widening — only
        // truly orphaned legacy rows fall through it.
        $sms = SmsMessage::with('sender')
            ->where('school_id', $me->school_id)
            ->where(function ($q) use ($student, $profile) {
                $q->where('related_id', $student)
                    ->orWhere(function ($q2) use ($profile) {
                        $q2->where('recipient_phone', $profile->parent_phone)
                            ->whereNull('related_id');
                    });
            })
            ->orderByDesc('created_at')
            // Stable tie-break — see SmsLogController::show.
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        // Tuition periods — both currently unpaid (with the per-period
        // "Mark paid" button) and a short paid-history tail so the
        // principal sees recent payments at a glance.
        $unpaidPeriods = $profile->tuitionPeriods()
            ->whereNull('cleared_at')
            ->orderByDesc('marked_at')
            ->get();
        $paidPeriods = $profile->tuitionPeriods()
            ->whereNotNull('cleared_at')
            ->orderByDesc('cleared_at')
            ->limit(10)
            ->get();

        return view('students.show', compact(
            'profile', 'grades', 'attendance', 'sms', 'canSendNote',
            'unpaidPeriods', 'paidPeriods',
        ));
    }

    /**
     * Full paginated grade history for one student. The /students/{id}
     * profile shows the 50 most recent grades inline as a "quick scan";
     * this page is the audit-quality archive a principal needs at a
     * parent meeting six years later. Same school-scope auth as show()
     * — every staff member can read; nothing is editable here.
     */
    public function gradeHistory(Request $request, string $student)
    {
        $me = $request->attributes->get('me');
        $profile = Student::with('class_')->where('id', $student)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        // Cursor over (created_at DESC, id DESC). Same shape used by the
        // SMS log — composite ordering with id as tiebreaker so two
        // grades entered in the same millisecond paginate stably.
        $grades = Grade::where('student_id', $student)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(50)
            ->withQueryString();

        $totalGrades = Grade::where('student_id', $student)->count();

        return view('students.grade-history', compact('profile', 'grades', 'totalGrades'));
    }

    /**
     * Full paginated attendance history. Same shape as gradeHistory().
     * Orders by `date DESC, created_at DESC` so the most recent school
     * day is on top regardless of when the row was actually written
     * (a back-filled day yesterday lands above today's entry only if
     * the date column says so).
     */
    public function attendanceHistory(Request $request, string $student)
    {
        $me = $request->attributes->get('me');
        $profile = Student::with('class_')->where('id', $student)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        $attendance = Attendance::where('student_id', $student)
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(60)
            ->withQueryString();

        $totalAttendance = Attendance::where('student_id', $student)->count();

        return view('students.attendance-history', compact('profile', 'attendance', 'totalAttendance'));
    }

    public function store(StudentStoreRequest $request, SmsService $sms)
    {
        $data = $request->validated();
        $me = $request->attributes->get('me');

        // Class must belong to this school. Teachers also need access to it.
        $classOk = SchoolClass::where('id', $data['class_id'])
            ->where('school_id', $me->school_id)->exists();
        if (! $classOk) {
            abort(403);
        }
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
                        ->with('error', __('stu.toast.capReached', ['cap' => School::STUDENT_CAP]))
                        ->withInput();
                }
                $existing->update([
                    'is_active' => true,
                    'class_id' => $data['class_id'],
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
                ->with('error', __('stu.toast.capReached', ['cap' => School::STUDENT_CAP]))
                ->withInput();
        }

        $id = (string) Str::uuid();
        Student::create(array_merge($data, [
            'id' => $id,
            'school_id' => $me->school_id,
            'parent_language' => $data['parent_language'] ?? 'am',
            'is_active' => true,
        ]));

        $sms->send(
            $me->school_id,
            $data['parent_name'],
            $data['parent_phone'],
            'welcome_new_student',
            [
                'childName' => $data['name'],
                'schoolName' => $me->school->name,
                'schoolPhone' => $me->school->phone,
            ],
            $data['parent_language'] ?? 'am',
            $id,
            $me->id,
        );

        return back()->with('toast', __('stu.toast.added', ['name' => $data['name']]));
    }

    public function update(StudentUpdateRequest $request, string $student, SmsService $sms)
    {
        $data = $request->validated();
        $me = $request->attributes->get('me');

        // Editing a student record (rename, parent contact, class move,
        // SMS-language) is principal-only. Subject + homeroom teachers
        // can already SEE every student in their class, but renames /
        // class moves cross other classrooms' boundaries and parent-
        // contact rotation is identity-affecting — both belong with the
        // school's principal. Closes a gap where any teacher who knew a
        // student's UUID could PATCH them across class boundaries.
        if (! $me->isPrincipal()) {
            abort(403);
        }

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
            if (! $classOk) {
                abort(403);
            }
        }

        // Detect phone rotation BEFORE the update so the new number gets
        // a welcome SMS. Mirrors the store() flow: the parent moving to
        // a new line should learn that school messages now come here,
        // and the school keeps an audit row tying the change to a send.
        $phoneChanged = isset($data['parent_phone'])
            && $data['parent_phone'] !== $row->parent_phone;

        // (school, name, parent_phone) is unique. Editing into another
        // student's pair — often an archived one — used to surface the
        // unique-index violation as a 500.
        $newName = $data['name'] ?? $row->name;
        $newPhone = $data['parent_phone'] ?? $row->parent_phone;
        $clash = Student::where('school_id', $me->school_id)
            ->where('id', '!=', $row->id)
            ->where('name', $newName)
            ->where('parent_phone', $newPhone)
            ->exists();
        if ($clash) {
            return back()
                ->with('error', __('stu.toast.duplicate', ['name' => $newName]))
                ->withInput();
        }

        $row->update($data);

        if ($phoneChanged) {
            $sms->send(
                $me->school_id,
                $row->parent_name,
                $row->parent_phone,
                'welcome_new_student',
                [
                    'childName' => $row->name,
                    'schoolName' => $me->school->name,
                    'schoolPhone' => $me->school->phone,
                ],
                $row->parent_language ?? 'am',
                $row->id,
                $me->id,
            );
        }

        return back()->with('toast', __('stu.toast.updated'));
    }

    public function destroy(Request $request, string $student)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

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
            if (! $isAssigned) {
                abort(403);
            }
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
                'childName' => $profile->name,
                'message' => $msg,
                'teacherName' => $me->name,
                // Pass the actual role so the SMS title matches who's
                // sending. A note from the principal reads "ርዕሰ መምህር
                // Hiwot ይላሉ", not "መምህር Hiwot ይላሉ".
                'senderRole' => $me->role,
                'schoolName' => $me->school->name,
            ],
            $profile->parent_language ?? 'am',
            $profile->id,
            $me->id,
        );

        if (! $result['ok']) {
            return back()->with('error', __('stu.note.failed', ['error' => $result['error'] ?? '']));
        }

        // Evening-push: notes are held until ~17:00 so the parent reads
        // them when the student is home and can talk about whatever the
        // teacher flagged. Tell the teacher the ETA so they don't think
        // it failed when the parent doesn't reply for 4 hours.
        if (! empty($result['deferred'])) {
            return back()->with('toast', __('stu.note.scheduled', [
                'parent' => $profile->parent_name,
                'time' => SmsService::nextEveningOpenLabel(),
            ]));
        }

        return back()->with('toast', __('stu.note.sent', ['parent' => $profile->parent_name]));
    }

    /**
     * Urgent variant of sendNote — for time-critical messages to ONE
     * parent ("pick up your child", fever, accident pickup). Bypasses
     * the 06:00–21:00 quiet window via the urgent_student_note template
     * (in Templates::QUIET_HOURS_BYPASS_TEMPLATES) so the parent's
     * phone buzzes regardless of the hour.
     *
     * Auth model mirrors sendNote — principal anywhere, teacher only
     * for students in their assigned classes — because urgent is a
     * staff-action category, not a power-tier. The bypass is bounded
     * by a per-school rate limit (services.sms.urgent_min_interval_minutes,
     * default 10): one urgent SMS per school per cooldown window.
     * Anchor lives on schools.last_urgent_sms_at so the gate is one
     * indexed read at compose time, not a scan over sms_messages.
     */
    public function sendUrgentNote(Request $request, string $student, SmsService $sms)
    {
        $me = $request->attributes->get('me');

        $profile = Student::where('id', $student)
            ->where('school_id', $me->school_id)
            ->where('is_active', true)
            ->firstOrFail();

        if (! $me->isPrincipal()) {
            $isAssigned = $me->classes()
                ->where('classes.id', $profile->class_id)
                ->exists();
            if (! $isAssigned) {
                abort(403);
            }
        }

        $data = $request->validate([
            'message' => 'required|string|min:3|max:200',
        ]);

        $msg = trim(preg_replace('/\s+/u', ' ', $data['message']));
        if ($msg === '') {
            return back()->with('error', __('stu.urgent.empty'));
        }

        // Rate-limit gate. Reload the school row so a stale cache from
        // an earlier request in the same worker can't let a second urgent
        // slip through inside the cooldown.
        $school = School::find($me->school_id);
        $waitSeconds = self::urgentRateLimitWaitSeconds($school);
        if ($waitSeconds > 0) {
            return back()->with('error', __('stu.urgent.rateLimited', [
                'wait' => self::formatUrgentWait($waitSeconds),
            ]));
        }

        $result = $sms->send(
            $me->school_id,
            $profile->parent_name,
            $profile->parent_phone,
            'urgent_student_note',
            [
                'childName' => $profile->name,
                'message' => $msg,
                'senderName' => $me->name,
                'senderRole' => $me->role,
                'schoolName' => $me->school->name,
            ],
            $profile->parent_language ?? 'am',
            $profile->id,
            $me->id,
        );

        if (! $result['ok']) {
            return back()->with('error', __('stu.urgent.failed', ['error' => $result['error'] ?? '']));
        }

        // Stamp the rate-limit anchor only on a successful send. A bad
        // phone or billing-blocked attempt shouldn't burn the school's
        // cooldown window — staff can fix the issue and re-send.
        $school->forceFill(['last_urgent_sms_at' => now()])->save();

        return back()->with('toast', __('stu.urgent.sent', ['parent' => $profile->parent_name]));
    }

    /**
     * Seconds remaining before this school may send another urgent SMS.
     * Returns 0 if no prior urgent exists or the cooldown has elapsed.
     * Single-column read on the schools row — see migration comment for
     * the reasoning behind anchoring on the row vs. cache vs. log scan.
     */
    public static function urgentRateLimitWaitSeconds(School $school): int
    {
        $intervalMinutes = (int) config('services.sms.urgent_min_interval_minutes', 10);
        if ($intervalMinutes <= 0 || $school->last_urgent_sms_at === null) {
            return 0;
        }

        $unlockAt = CarbonImmutable::parse($school->last_urgent_sms_at)
            ->addMinutes($intervalMinutes);
        $now = CarbonImmutable::now();
        if ($unlockAt->lessThanOrEqualTo($now)) {
            return 0;
        }

        return (int) ceil($now->diffInSeconds($unlockAt, false));
    }

    /**
     * Render a wait-seconds value as a short human label for the
     * cooldown error toast. Up to 60s reads as "30 seconds"; past
     * that, "about N min". Honest for the last-minute branch where
     * "1 min" would be a worse approximation than "30 seconds".
     */
    private static function formatUrgentWait(int $seconds): string
    {
        if ($seconds <= 60) {
            return __('stu.urgent.waitSeconds', ['seconds' => $seconds]);
        }

        return __('stu.urgent.waitMinutes', ['minutes' => (int) ceil($seconds / 60)]);
    }

    public function showImport(Request $request)
    {
        return view('students.import', [
            'classes' => $request->attributes->get('availableClasses'),
        ]);
    }

    public function import(Request $request, ImportStudents $importStudents)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:4096',
            'class_id' => 'required|string',
        ]);
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $classId = (string) $request->input('class_id');
        // Verify the chosen class belongs to this school. Done here in
        // the controller (HTTP-side authorisation) so the action stays
        // tenancy-agnostic — pass it the school + class id and trust both.
        $classOk = SchoolClass::where('id', $classId)
            ->where('school_id', $me->school_id)
            ->exists();
        if (! $classOk) {
            abort(403);
        }

        $result = $importStudents($me->school, $classId, $request->file('csv_file')->getPathname());

        if (! $result['ok']) {
            return back()->with('toast', match ($result['reason']) {
                'read_failed' => __('stu.import.toast.readFailed'),
                'missing_headers' => __('stu.import.toast.missingHeaders', [
                    'cols' => implode(', ', $result['cols'] ?? []),
                ]),
                'db_error' => __('stu.import.toast.dbError', ['error' => $result['error'] ?? '']),
                default => __('stu.import.toast.readFailed'),
            });
        }

        // Result banner pulls class name for context — uploading a CSV
        // is high-stakes and "Imported 23." in a 4-second top toast
        // wasn't landing. The page-local banner names the class, the
        // count, and gives the principal a primary "View students" CTA
        // so they can confirm the rows are actually there.
        $className = SchoolClass::where('id', $classId)->value('name');

        return back()
            ->with('importResult', [
                'created' => $result['created'],
                'skipped' => count($result['skipped']),
                'class_id' => $classId,
                'class_name' => $className,
            ])
            ->with('importSkipped', $result['skipped']);
    }

    /** Download a starter CSV with the right headers + one example row. */
    public function importTemplate(Request $request)
    {
        // Match the gate on showImport / import: import is principal-only,
        // so its companion template download is too. Low-risk on its own
        // (just column headers), but keeping the surface consistent means
        // teachers don't see a download link they can't actually use.
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $csv = "name,parent_name,parent_phone,parent_language\n";
        $csv .= "Abel Bekele,Bekele Tadesse,0911000111,am\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="temhirt-students-template.csv"',
        ]);
    }

    /**
     * Toggle the tuition_overdue flag on one student. Wraps the period
     * model: marking overdue creates a new tuition_periods row with
     * the supplied label (defaults to 'Outstanding' if blank, matching
     * the migration's backfill convention); clearing closes ALL the
     * student's unpaid periods at once. Principal-only because
     * teachers don't drive payments.
     *
     * For per-period add/clear (which is what month-by-month schools
     * actually need), use the dedicated /tuition/period routes —
     * this toggle remains as the simple "single binary" path for
     * principals who haven't graduated to the period-aware UI.
     */
    public function setTuition(Request $request, string $student)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $data = $request->validate([
            'overdue' => 'required|boolean',
            'period_label' => 'nullable|string|max:64',
            'amount' => 'nullable|integer|min:1|max:10000000',
            'note' => 'nullable|string|max:200',
        ]);

        $row = Student::where('id', $student)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        if ((bool) $data['overdue']) {
            $label = trim((string) ($data['period_label'] ?? '')) !== ''
                ? trim((string) $data['period_label'])
                : 'Outstanding';
            self::addPeriodFor($row, $label, $data['note'] ?? null, $data['amount'] ?? null);
        } else {
            self::clearAllPeriodsFor($row, $me->id);
        }

        return back()->with('toast', $data['overdue']
            ? __('stu.tuition.toast.marked', ['name' => $row->name])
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
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $row = Student::where('id', $student)
            ->where('school_id', $me->school_id)
            ->where('is_active', true)
            ->firstOrFail();

        if (! $row->tuition_overdue) {
            return back()->with('error', __('stu.tuition.notOverdue'));
        }

        // Pull the period labels owed so the SMS body lists them
        // explicitly. Falls back to legacy tuition_note inside the
        // template if no period rows exist (back-compat).
        $owed = self::owedSummary(TuitionPeriod::where('student_id', $row->id)
            ->whereNull('cleared_at')
            ->orderBy('marked_at')
            ->get(['period_label', 'amount']));

        $result = $sms->send(
            $me->school_id,
            $row->parent_name,
            $row->parent_phone,
            'tuition_overdue',
            [
                'childName' => $row->name,
                'periods' => $owed['periods'],
                'total' => $owed['total'],
                'note' => $row->tuition_note ?? '',
                'schoolPhone' => $me->school->phone ?? '',
                'schoolName' => $me->school->name,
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
    public function sendTuitionRemindersBulk(Request $request)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $q = Student::where('school_id', $me->school_id)
            ->where('is_active', true)
            ->where('tuition_overdue', true);

        if ($classId = $request->input('class_id')) {
            $q->where('class_id', $classId);
        }

        $rows = $q->get(['id', 'name', 'parent_name', 'parent_phone', 'parent_language', 'tuition_note']);
        if ($rows->isEmpty()) {
            return back()->with('toast', __('stu.tuition.toast.noneOverdue'));
        }

        // Per-student period labels for the SMS body. One query for the
        // full overdue cohort batched into a {student_id => "Apr, May"}
        // map — the reminder template reads from this so the parent
        // sees exactly which periods they owe rather than a vague
        // "tuition unpaid."
        $periodsByStudent = TuitionPeriod::where('school_id', $me->school_id)
            ->whereIn('student_id', $rows->pluck('id'))
            ->whereNull('cleared_at')
            ->orderBy('marked_at')
            ->get(['student_id', 'period_label', 'amount'])
            ->groupBy('student_id')
            ->map(fn ($group) => self::owedSummary($group));

        // Pre-filter rows whose parent already received a fee reminder
        // inside the cooldown window. The gateway would skip them
        // anyway (Templates::cooldownMinutesFor('fee') = 24h), but
        // queuing the job for them makes the toast lie ("30 reminders
        // sent" when really 25 will silently skip). Filter here so the
        // toast counts the actually-sendable recipients.
        $cooldownStart = now()->subMinutes(Templates::cooldownMinutesFor('fee'));
        $cooldownedIds = SmsMessage::where('school_id', $me->school_id)
            ->where('type', 'fee')
            ->whereIn('related_id', $rows->pluck('id'))
            ->whereIn('status', ['sent', 'delivered', 'pending', 'scheduled'])
            ->where('created_at', '>=', $cooldownStart)
            ->pluck('related_id')
            ->all();

        $sendable = $rows->whereNotIn('id', $cooldownedIds);
        $skippedCount = $rows->count() - $sendable->count();

        if ($sendable->isEmpty()) {
            // Everyone in the overdue list got a reminder in the last
            // 24h. Don't queue an empty job; tell the principal what
            // they actually need to know — when they can try again.
            return back()->with('toast', __('stu.tuition.toast.allCooldowned', [
                'count' => $rows->count(),
            ]));
        }

        // Queued because for a school's whole overdue list this can run
        // 50+ gateway calls — at ~200ms each, that's > 10s blocking the
        // principal's request. Per-recipient because tuition_overdue's
        // body has child-specific fields (childName, tuition_note), so
        // the shared-body broadcast() path doesn't apply.
        //
        // Per-student vars are pinned now (the period list / note that
        // applied at click-time is what the parent should read) but the
        // job re-fetches parent_phone at handle() time — so a phone
        // update during the queue's quiet-hour wait still wins.
        $perStudentVars = $sendable->mapWithKeys(fn ($row) => [
            $row->id => [
                'childName' => $row->name,
                'periods' => $periodsByStudent[$row->id]['periods'] ?? '',
                'total' => $periodsByStudent[$row->id]['total'] ?? '',
                // Keep `note` populated for back-compat — the template
                // falls back to it when `periods` is empty (e.g. legacy
                // rows that don't yet have period rows).
                'note' => $row->tuition_note ?? '',
            ],
        ])->all();

        SendPerRecipientSms::dispatch(
            $me->school_id,
            $sendable->pluck('id')->all(),
            'tuition_overdue',
            $perStudentVars,
            [
                'schoolPhone' => $me->school->phone ?? '',
                'schoolName' => $me->school->name,
            ],
            $me->id,
        );

        $toastKey = $skippedCount > 0
            ? 'stu.tuition.toast.bulkSentWithSkips'
            : 'stu.tuition.toast.bulkSent';

        return back()->with('toast', __($toastKey, [
            'count' => $sendable->count(),
            'skipped' => $skippedCount,
        ]));
    }

    /**
     * Bulk-clear tuition_overdue for the selected students. Driven by the
     * checkboxes on /students — when a school collects 30 weekly payments
     * (cash, Telebirr direct, bank transfer), 30 separate toggle clicks
     * is friction without value. One submit clears them all in one
     * UPDATE.
     *
     * Always principal-only (teachers don't drive payments). Tenant-
     * scoped: the WHERE on school_id refuses crafted IDs from another
     * school, even if the form is tampered with. Notes are blanked
     * because they're contextual to the unpaid state — keeping a "Term
     * 1 + Term 2" note on a now-cleared row is just stale data.
     */
    public function clearTuitionBulk(Request $request)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $data = $request->validate([
            'student_ids' => 'required|array|min:1|max:500',
            'student_ids.*' => 'required|string',
        ]);

        // Close every unpaid period for the selected students in one
        // UPDATE — semantically "these N parents paid in full." A
        // school billing monthly with 3 periods owed per student
        // closes all 3 in one click; the per-period clear path is for
        // partial payments where only April was paid but May/June
        // stay owing.
        $periodIds = TuitionPeriod::where('school_id', $me->school_id)
            ->whereIn('student_id', $data['student_ids'])
            ->whereNull('cleared_at')
            ->pluck('id');

        if ($periodIds->isEmpty()) {
            return back()->with('error', __('stu.tuition.toast.bulkClearNoop'));
        }

        TuitionPeriod::whereIn('id', $periodIds)->update([
            'cleared_at' => now(),
            'cleared_by' => $me->id,
        ]);

        // Recompute the denormalized boolean for every affected student
        // and blank the legacy free-form tuition_note (now superseded by
        // per-period notes; leaving it populated would be stale audit
        // residue on a now-cleared row).
        $studentIds = TuitionPeriod::whereIn('id', $periodIds)
            ->pluck('student_id')->unique();
        self::recomputeOverdueForMany($studentIds);
        Student::whereIn('id', $studentIds)
            ->whereNotNull('tuition_note')
            ->update(['tuition_note' => null]);

        return back()->with('toast', __('stu.tuition.toast.bulkCleared', [
            'count' => $studentIds->count(),
        ]));
    }

    /**
     * Add a specific tuition period to one student. Used by the
     * student-profile UI when the principal wants to be precise about
     * which period (e.g. "May 2026") rather than dumping into the
     * generic 'Outstanding' bucket.
     */
    public function addTuitionPeriod(Request $request, string $student)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $data = $request->validate([
            'period_label' => 'required|string|min:1|max:64',
            'amount' => 'nullable|integer|min:1|max:10000000',
            'note' => 'nullable|string|max:200',
        ]);

        $row = Student::where('id', $student)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        self::addPeriodFor($row, trim($data['period_label']), $data['note'] ?? null, $data['amount'] ?? null);

        return back()->with('toast', __('stu.tuition.toast.periodAdded', [
            'name' => $row->name,
            'period' => $data['period_label'],
        ]));
    }

    /**
     * Mark one specific period as paid. The student stays overdue if
     * other periods remain unpaid; flips to cleared only when this was
     * their last outstanding row.
     */
    public function clearTuitionPeriod(Request $request, string $period)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $row = TuitionPeriod::where('id', $period)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        if ($row->cleared_at !== null) {
            return back()->with('error', __('stu.tuition.toast.periodAlreadyCleared'));
        }

        $row->update([
            'cleared_at' => now(),
            'cleared_by' => $me->id,
        ]);
        self::recomputeOverdueFor($row->student_id);

        return back()->with('toast', __('stu.tuition.toast.periodCleared', [
            'period' => $row->period_label,
        ]));
    }

    /**
     * Bulk-add the same period to many students. The realistic workflow
     * for a school billing monthly: at the start of May, the office
     * marks every student who hasn't paid this month overdue for "May
     * 2026" in one submit instead of clicking through 30 profiles.
     */
    public function addTuitionPeriodBulk(Request $request)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $data = $request->validate([
            'student_ids' => 'required|array|min:1|max:500',
            'student_ids.*' => 'required|string',
            'period_label' => 'required|string|min:1|max:64',
            'amount' => 'nullable|integer|min:1|max:10000000',
            'note' => 'nullable|string|max:200',
        ]);

        // Tenant-scoped student fetch — refuse crafted ids from
        // another school silently. (Same shape as clearTuitionBulk.)
        $rows = Student::where('school_id', $me->school_id)
            ->whereIn('id', $data['student_ids'])
            ->where('is_active', true)
            ->get(['id']);

        if ($rows->isEmpty()) {
            return back()->with('error', __('stu.tuition.toast.bulkAddNoop'));
        }

        $label = trim($data['period_label']);
        $now = now();
        $insert = $rows->map(fn ($s) => [
            'id' => (string) Str::uuid(),
            'school_id' => $me->school_id,
            'student_id' => $s->id,
            'period_label' => $label,
            'amount' => $data['amount'] ?? null,
            'note' => $data['note'] ?? null,
            'marked_at' => $now,
            'cleared_at' => null,
            'cleared_by' => null,
            'created_at' => $now,
        ])->all();

        DB::table('tuition_periods')->insert($insert);
        Student::whereIn('id', $rows->pluck('id'))->update(['tuition_overdue' => true]);

        return back()->with('toast', __('stu.tuition.toast.bulkAdded', [
            'count' => $rows->count(),
            'period' => $label,
        ]));
    }

    /**
     * Helpers — co-located so the controller's setTuition / bulk paths /
     * dedicated period routes all maintain the periods table the same
     * way. Keeps the denormalized students.tuition_overdue boolean in
     * sync with "any uncleared periods exist" without scattering the
     * recompute logic.
     */
    /**
     * What a reminder says is owed: the period labels, and the total in
     * birr ("7,000") when every owed period has an amount. A total over
     * only some of them would understate the debt, so it is left out.
     *
     * @param  Collection<int, TuitionPeriod>  $periods
     * @return array{periods: string, total: string}
     */
    private static function owedSummary($periods): array
    {
        $labels = $periods->pluck('period_label')->unique()->implode(', ');
        $complete = $periods->isNotEmpty() && $periods->every(fn ($p) => $p->amount !== null);

        return [
            'periods' => $labels,
            'total' => $complete ? number_format((int) $periods->sum('amount')) : '',
        ];
    }

    private static function addPeriodFor(Student $student, string $periodLabel, ?string $note, ?int $amount = null): TuitionPeriod
    {
        $period = TuitionPeriod::create([
            'id' => (string) Str::uuid(),
            'school_id' => $student->school_id,
            'student_id' => $student->id,
            'period_label' => $periodLabel,
            'amount' => $amount,
            'note' => $note,
            'marked_at' => now(),
        ]);
        $student->update(['tuition_overdue' => true]);

        return $period;
    }

    private static function clearAllPeriodsFor(Student $student, ?string $clearedBy): int
    {
        $count = TuitionPeriod::where('student_id', $student->id)
            ->whereNull('cleared_at')
            ->update([
                'cleared_at' => now(),
                'cleared_by' => $clearedBy,
            ]);
        $student->update([
            'tuition_overdue' => false,
            'tuition_note' => null,
        ]);

        return (int) $count;
    }

    private static function recomputeOverdueFor(string $studentId): void
    {
        $hasUnpaid = TuitionPeriod::where('student_id', $studentId)
            ->whereNull('cleared_at')
            ->exists();
        Student::where('id', $studentId)->update(['tuition_overdue' => $hasUnpaid]);
    }

    /**
     * Batch form of recomputeOverdueFor. The bulk-clear path can touch up
     * to 500 students in one submit; calling the single-row version in a
     * loop fired 2 queries per student (an EXISTS plus an UPDATE), so a
     * full-class "mark paid" click cost ~1000 round-trips. This resolves
     * the same state in three statements regardless of N: one grouped
     * lookup of who still owes, then one UPDATE per boolean value.
     *
     * @param  iterable<int,string>  $studentIds
     */
    private static function recomputeOverdueForMany(iterable $studentIds): void
    {
        $ids = collect($studentIds)->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }

        $stillUnpaid = TuitionPeriod::whereIn('student_id', $ids)
            ->whereNull('cleared_at')
            ->distinct()
            ->pluck('student_id')
            ->all();

        // whereNotIn with an empty list is a no-op filter in Laravel, so
        // the "everyone is cleared" case still updates the whole set.
        Student::whereIn('id', $ids)
            ->whereNotIn('id', $stillUnpaid)
            ->update(['tuition_overdue' => false]);

        if (! empty($stillUnpaid)) {
            Student::whereIn('id', $stillUnpaid)
                ->update(['tuition_overdue' => true]);
        }
    }
}

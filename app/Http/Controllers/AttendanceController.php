<?php

namespace App\Http\Controllers;

use App\Http\Requests\AttendanceSaveRequest;
use App\Jobs\SendPerRecipientSms;
use App\Models\Attendance;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\SmsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AttendanceController extends Controller
{
    public function show(Request $request)
    {
        $me = $request->attributes->get('me');
        $available = $request->attributes->get('availableClasses');
        $active = $request->attributes->get('activeClass');

        if ($available->isEmpty()) {
            return view('attendance', [
                'students' => collect(),
                'activeClass' => null,
            ]);
        }

        // ?class= URL override → cookie scope → first accessible.
        if ($paramClass = $request->query('class')) {
            $active = $available->firstWhere('id', $paramClass) ?? $active;
        }

        // "Today" is the school's day in Addis — UTC's date is still
        // yesterday's until 03:00 Addis.
        $todayDate = CarbonImmutable::now('Africa/Addis_Ababa')->toDateString();
        $date = (string) $request->query('date', $todayDate);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! strtotime($date)) {
            $date = $todayDate;
        }

        // Future dates aren't meaningful for attendance — clamp to today.
        if ($date > $todayDate) {
            $date = $todayDate;
        }

        // Class-day gate: if today (or the chosen date) isn't on this
        // school's school-week, we don't pretend everyone is absent.
        // The view shows a "no class today" banner instead, the form is
        // hidden, and absent SMS won't fire on save.
        $isClassDay = $me->school->isClassDay(CarbonImmutable::parse($date));

        // Noon cutoff for *today*. Attendance has to be marked in the
        // morning so a parent's "is my kid in class?" question gets a
        // useful answer before lunch — a 2pm absent SMS for a kid who
        // didn't show that morning is just guilt-tripping the family
        // about something they could have addressed hours earlier.
        // Past dates are read-only via $isPast; this only locks today.
        $todayLocal = CarbonImmutable::now('Africa/Addis_Ababa');
        $isToday = $date === $todayDate;
        $isAfterNoonToday = $isToday && $todayLocal->hour >= 12;
        // Don't open the form before kids are in class — defaults to 06:00
        // (matches the SMS send window). Removes the awkward "I marked
        // attendance at midnight, why does the toast say tomorrow morning?"
        // edge case by simply not letting the save happen that early.
        $smsWindowStart = (string) config('services.sms.send_window_start', '06:00');
        $isBeforeSchoolDay = $isToday && $todayLocal->format('H:i') < $smsWindowStart;

        // Pull existing rows for that day, then build the records map. On
        // a class day with no record yet, default to `absent` so the
        // teacher actively confirms presence. On a non-class-day we leave
        // status null — the form is read-only there anyway.
        $existing = Attendance::where('class_id', $active->id)
            ->where('date', $date)
            ->whereIn('student_id', function ($q) use ($active) {
                $q->select('id')->from('students')
                    ->where('class_id', $active->id)->where('is_active', true);
            })
            ->pluck('status', 'student_id');

        $students = Student::where('class_id', $active->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function ($s) use ($existing, $isClassDay) {
                $s->attendance_status = $existing[$s->id]
                    ?? ($isClassDay ? 'absent' : 'present');

                return $s;
            });

        // Read-only for anyone who isn't the class's primary teacher (or a
        // principal). Subject teachers see attendance but can't change it
        // — it's a single daily snapshot owned by the homeroom teacher.
        $isPrimaryTeacher = $me->isPrincipal();
        if ($active && ! $isPrimaryTeacher) {
            $isPrimaryTeacher = (bool) $me->classes()
                ->where('classes.id', $active->id)
                ->wherePivot('is_primary', true)
                ->exists();
        }

        return view('attendance', [
            'activeClass' => $active,
            'classes' => $available,
            'date' => $date,
            'isToday' => $isToday,
            'isPast' => $date < $todayDate,
            'isClassDay' => $isClassDay,
            'isAfterNoonToday' => $isAfterNoonToday,
            'isBeforeSchoolDay' => $isBeforeSchoolDay,
            'smsWindowStart' => $smsWindowStart,
            'isPrimaryTeacher' => $isPrimaryTeacher,
            'students' => $students,
            'school' => $me->school,
        ]);
    }

    public function save(AttendanceSaveRequest $request)
    {
        // Structural validation, JSON-decode, same-day check, and noon
        // cutoff are all handled in AttendanceSaveRequest. What remains
        // here is tenant-scoped authorization and the actual write.
        $data = $request->validated();
        $me = $request->attributes->get('me');

        // Class-day gate: refuse to save (and absent-SMS-blast) on a day
        // the school doesn't run. The UI hides the form, this is the
        // server backstop. Saturday/Sunday by default; configurable per
        // school in Settings → School.
        if (! $me->school->isClassDay(CarbonImmutable::parse($data['date']))) {
            return back()->with('error', __('att.error.notClassDay'));
        }

        // ── Tenant isolation ────────────────────────────────────────
        // 1. Class must belong to this school.
        $classRow = SchoolClass::where('id', $data['class_id'])
            ->where('school_id', $me->school_id)
            ->first();
        if (! $classRow) {
            abort(403);
        }

        // 2. Only the PRIMARY (homeroom) teacher of the class — or a
        // principal — can mark attendance. Subject teachers see the same
        // class but don't track per-period attendance: it's once per day
        // per class so parents get a single coherent SMS, not one per
        // period. The `is_primary` flag on teacher_classes is the gate.
        if (! $me->isPrincipal()) {
            $assignment = $me->classes()
                ->where('classes.id', $data['class_id'])
                ->wherePivot('is_primary', true)
                ->first();
            if (! $assignment) {
                abort(403);
            }
        }

        // 3. Every student id in the form must belong to this class + school.
        // The form lists only this class's roster, but a crafted POST could
        // smuggle student ids from another class/school — which would mark
        // attendance for them and (for absences) send SMS to their parents
        // on this school's billing.
        $submittedIds = collect($data['records'])->pluck('id')->unique()->values();
        $validIds = Student::where('school_id', $me->school_id)
            ->where('class_id', $data['class_id'])
            ->where('is_active', true)
            ->whereIn('id', $submittedIds)
            ->pluck('id');
        if ($validIds->count() !== $submittedIds->count()) {
            abort(403);
        }

        $absentIds = collect($data['records'])->where('status', 'absent')->pluck('id');

        // Returns the students who are absent now but weren't already
        // marked absent today (in any class — a mid-morning class move
        // must not re-alert). Re-saving to fix one late arrival used to
        // re-text every other absent child's parent.
        $newlyAbsentIds = DB::transaction(function () use ($data, $me, $absentIds) {
            $studentIds = collect($data['records'])->pluck('id');

            $alreadyAbsent = Attendance::where('date', $data['date'])
                ->whereIn('student_id', $studentIds)
                ->where('status', 'absent')
                ->lockForUpdate()
                ->pluck('student_id');

            // Replace today's rows for these students, in any class: one
            // row per child per day (unique index). A child moved from 4A
            // to 4B mid-morning keeps only the latest mark.
            Attendance::where('date', $data['date'])
                ->whereIn('student_id', $studentIds)
                ->delete();

            $rows = collect($data['records'])->map(fn ($r) => [
                'id' => (string) Str::uuid(),
                'student_id' => $r['id'],
                'class_id' => $data['class_id'],
                'date' => $data['date'],
                'status' => $r['status'],
                'marked_by' => $me->id,
                'created_at' => now(),
            ])->all();

            Attendance::insert($rows);

            return $absentIds->diff($alreadyAbsent)->values();
        });

        // Queue SMS to absent students' parents instead of sending inline.
        // 30 absent kids × ~200ms gateway round-trip = a 6-second hang for
        // the teacher who just clicked Save. Off the request thread, the
        // click returns instantly; the queue worker handles the gateway
        // calls. Re-scope the student lookup so even if validation above
        // ever drifts, cross-school IDs are refused as a backstop.
        if ($newlyAbsentIds->isNotEmpty()) {
            // Re-scope by school + class as a backstop against any future
            // validator drift — only IDs that pass this filter get queued.
            // The job re-fetches each student at send-time to pick up the
            // *latest* parent_phone (a parent who updates their number
            // before quiet-hours releases shouldn't get the stale one).
            $absentStudents = Student::where('school_id', $me->school_id)
                ->where('class_id', $data['class_id'])
                ->whereIn('id', $newlyAbsentIds)
                ->get(['id', 'name']);
            $school = $me->school;

            $perStudentVars = $absentStudents
                ->mapWithKeys(fn ($s) => [$s->id => ['childName' => $s->name]])
                ->all();

            SendPerRecipientSms::dispatch(
                $me->school_id,
                $absentStudents->pluck('id')->all(),
                'absent_alert',
                $perStudentVars,
                [
                    'schoolName' => $school->name,
                    'schoolPhone' => $school->phone,
                ],
                $me->id,
            );
        }

        // Toast must match what SmsService will do for each absent_alert.
        // Attendance dispatches a job (async), so we can't read the real
        // send() result — predict via SmsService::previewOutcome.
        // 'skip-stale' is rare in practice (AttendanceSaveRequest already
        // refuses post-noon saves) but the toast covers it for the
        // belt-and-suspenders case where the validator ever loosens.
        if ($absentIds->isEmpty()) {
            $toast = __('att.toast.allPresent');
        } elseif ($newlyAbsentIds->isEmpty()) {
            $toast = __('att.toast.savedNoNewAbsent');
        } else {
            $params = ['absent' => $newlyAbsentIds->count()];
            // 'defer-evening' is theoretically unreachable here (absent
            // is not in EVENING_PUSH_TYPES) but the previewOutcome union
            // includes it, so the match must be exhaustive to satisfy
            // phpstan. Treat it the same as 'defer' for safety.
            $toast = match (SmsService::previewOutcome('absent')) {
                'send' => __('att.toast.savedSms', $params),
                'defer', 'defer-evening' => __('att.toast.savedSmsPaused', $params + ['time' => SmsService::nextWindowOpenLabel()]),
                'skip-stale' => __('att.toast.savedSmsTooLate', $params),
            };
        }

        return back()->with('toast', $toast);
    }
}

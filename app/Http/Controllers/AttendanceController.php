<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AttendanceController extends Controller
{
    public function show(Request $request)
    {
        $me = $request->attributes->get('me');
        $available = $request->attributes->get('availableClasses');
        $active    = $request->attributes->get('activeClass');

        if ($available->isEmpty()) {
            return view('attendance', [
                'students'    => collect(),
                'activeClass' => null,
            ]);
        }

        // ?class= URL override → cookie scope → first accessible.
        if ($paramClass = $request->query('class')) {
            $active = $available->firstWhere('id', $paramClass) ?? $active;
        }

        $todayDate = now()->toDateString();
        $date      = $request->query('date', $todayDate);

        // Future dates aren't meaningful for attendance — clamp to today.
        if ($date > $todayDate) $date = $todayDate;

        // Class-day gate: if today (or the chosen date) isn't on this
        // school's school-week, we don't pretend everyone is absent.
        // The view shows a "no class today" banner instead, the form is
        // hidden, and absent SMS won't fire on save.
        $isClassDay = $me->school->isClassDay(\Carbon\CarbonImmutable::parse($date));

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
            'classes'     => $available,
            'date'        => $date,
            'isToday'     => $date === $todayDate,
            'isPast'      => $date < $todayDate,
            'isClassDay'  => $isClassDay,
            'isPrimaryTeacher' => $isPrimaryTeacher,
            'students'    => $students,
            'school'      => $me->school,
        ]);
    }

    public function save(Request $request, SmsService $sms)
    {
        // Form submits `records` as a JSON string. Decode before validation.
        if (is_string($request->input('records'))) {
            $decoded = json_decode($request->input('records'), true);
            $request->merge(['records' => is_array($decoded) ? $decoded : []]);
        }

        $data = $request->validate([
            'class_id'         => 'required|string',
            'date'             => 'required|date_format:Y-m-d',
            'records'          => 'required|array',
            'records.*.id'     => 'required|string',
            'records.*.status' => 'required|in:present,absent',
        ]);

        // Attendance can only be recorded for TODAY. Past days are read-only
        // (the day already happened) and future days are nonsensical. The UI
        // disables the form for those cases — this is the server backstop.
        if ($data['date'] !== now()->toDateString()) {
            return back()->with('error', __('att.error.notToday'));
        }

        $me = $request->attributes->get('me');

        // Class-day gate: refuse to save (and absent-SMS-blast) on a day
        // the school doesn't run. The UI hides the form, this is the
        // server backstop. Saturday/Sunday by default; configurable per
        // school in Settings → School.
        if (! $me->school->isClassDay(\Carbon\CarbonImmutable::parse($data['date']))) {
            return back()->with('error', __('att.error.notClassDay'));
        }

        // ── Tenant isolation ────────────────────────────────────────
        // 1. Class must belong to this school.
        $classRow = \App\Models\SchoolClass::where('id', $data['class_id'])
            ->where('school_id', $me->school_id)
            ->first();
        if (! $classRow) abort(403);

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
            if (! $assignment) abort(403);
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

        DB::transaction(function () use ($data, $me) {
            $studentIds = collect($data['records'])->pluck('id');

            // Replace today's rows for these students.
            Attendance::where('class_id', $data['class_id'])
                ->where('date', $data['date'])
                ->whereIn('student_id', $studentIds)
                ->delete();

            $rows = collect($data['records'])->map(fn ($r) => [
                'id'         => (string) Str::uuid(),
                'student_id' => $r['id'],
                'class_id'   => $data['class_id'],
                'date'       => $data['date'],
                'status'     => $r['status'],
                'marked_by'  => $me->id,
                'created_at' => now(),
            ])->all();

            Attendance::insert($rows);
        });

        // Send SMS to absent students' parents — re-scope the lookup so
        // even if the validation above ever drifts, the SMS query refuses
        // cross-school student IDs as a backstop.
        $absentIds = collect($data['records'])->where('status', 'absent')->pluck('id');
        $smsSent = 0;
        $smsFailed = 0;

        if ($absentIds->isNotEmpty()) {
            $absentStudents = Student::where('school_id', $me->school_id)
                ->where('class_id', $data['class_id'])
                ->whereIn('id', $absentIds)
                ->get();
            $school = School::find($me->school_id);

            foreach ($absentStudents as $s) {
                $r = $sms->send(
                    $me->school_id,
                    $s->parent_name,
                    $s->parent_phone,
                    'absent_alert',
                    [
                        'childName'   => $s->name,
                        'schoolName'  => $school->name,
                        'schoolPhone' => $school->phone,
                    ],
                    $s->parent_language,
                    $s->id,
                    $me->id,
                );
                $r['ok'] ? $smsSent++ : $smsFailed++;
            }
        }

        return back()->with('toast',
            $absentIds->isEmpty()
                ? __('att.toast.allPresent')
                : __('att.toast.savedSms', ['sent' => $smsSent, 'absent' => $absentIds->count()])
        );
    }
}

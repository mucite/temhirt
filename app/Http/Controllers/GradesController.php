<?php

namespace App\Http\Controllers;

use App\Models\Grade;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\SmsService;
use App\Sms\Subjects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GradesController extends Controller
{
    public function show(Request $request)
    {
        $me = $request->attributes->get('me');
        $active = $request->attributes->get('activeClass');

        // For non-principals: students are filtered to their assigned classes.
        // Principals see every class in the school.
        $rosterQ = Student::with('class_')
            ->where('school_id', $me->school_id)
            ->where('is_active', true);
        if ($active) {
            $rosterQ->where('class_id', $active->id);
        } elseif (! $me->isPrincipal()) {
            $rosterQ->whereIn('class_id', $me->classes()->pluck('classes.id'));
        }

        $students = $rosterQ->orderBy('name')->get();

        $recent = Grade::with('student')
            ->whereIn('student_id', $students->pluck('id'))
            ->orderByDesc('created_at')
            ->limit(15)
            ->get();

        // Subject filtering rules per class:
        //   1. Start with the school's per-grade-level subject list.
        //   2. For non-principals, intersect with the teacher's assigned
        //      `teacher_classes.subjects` (if non-empty for that class).
        // Principals always see the full school list.
        $teacherSubjectsByClass = [];
        if (! $me->isPrincipal()) {
            foreach ($me->classes as $c) {
                $assigned = $c->pivot->subjects;
                if (is_string($assigned)) {
                    $assigned = json_decode($assigned, true);
                }
                if (is_array($assigned) && count($assigned)) {
                    $teacherSubjectsByClass[$c->id] = array_values(array_filter(array_map('trim', $assigned)));
                }
            }
        }

        // Keyed by class, so compute it per class — not per student. The
        // previous loop walked the whole roster and recomputed the same
        // list for every child in a class, which on an 800-student school
        // meant 800 effectiveSubjects() calls (plus the array_map /
        // array_filter passes below) to produce a handful of entries.
        $subjectsByClass = [];
        foreach ($students as $s) {
            if (isset($subjectsByClass[$s->class_id])) {
                continue;
            }
            $grade = $s->class_->grade_level ?? null;
            $schoolList = $me->school->effectiveSubjects($grade);
            if (! $me->isPrincipal() && isset($teacherSubjectsByClass[$s->class_id])) {
                // Preserve school's order, restrict to teacher's set.
                $allowed = $teacherSubjectsByClass[$s->class_id];
                $allowedLower = array_map('mb_strtolower', $allowed);
                $schoolList = array_values(array_filter(
                    $schoolList,
                    fn ($subj) => in_array(mb_strtolower($subj), $allowedLower, true),
                ));
                // If the teacher's assigned subjects aren't in the school
                // list (e.g. names typed differently), still show them as-is.
                $subjectsByClass[$s->class_id] = ! empty($schoolList) ? $schoolList : $allowed;
            } else {
                $subjectsByClass[$s->class_id] = $schoolList;
            }
        }

        return view('grades', [
            'me' => $me,
            'students' => $students,
            'recentGrades' => $recent,
            'activeClass' => $active,
            'subjectsByClass' => $subjectsByClass,
            'hasCustomSubjects' => $me->school->hasCustomSubjects(),
        ]);
    }

    public function save(Request $request, SmsService $sms)
    {
        // The form serializes the rows array as a JSON string in the `grades`
        // hidden field. Decode it before validation so the array rules apply.
        if (is_string($request->input('grades'))) {
            $decoded = json_decode($request->input('grades'), true);
            $request->merge(['grades' => is_array($decoded) ? $decoded : []]);
        }

        $data = $request->validate([
            'student_id' => 'required|string',
            'class_id' => 'required|string',
            'term' => 'nullable|string|max:64',
            'grades' => 'required|array|min:1|max:15',
            'grades.*.subject' => 'required|string|max:100',
            'grades.*.score' => 'required|numeric|min:0|max:1000',
            'grades.*.max_score' => 'required|numeric|min:1|max:1000',
            // Score must not exceed Out-of. Pre-fix, "150/100" was
            // accepted, sent to the parent as "150%" rendered green,
            // and undermined the school's credibility. The check is the
            // manual loop below, not an `lte` rule — see why there.
        ]);

        // Inline cross-field check — Laravel's `lte` rule doesn't
        // dereference array siblings cleanly across rows, so we fall
        // back to a manual loop with a clear message that names the
        // offending row. Cheaper than adding a custom request class
        // for one rule.
        foreach ($data['grades'] as $idx => $g) {
            if ((float) $g['score'] > (float) $g['max_score']) {
                throw ValidationException::withMessages([
                    "grades.{$idx}.score" => __('grades.error.scoreOverMax', [
                        'subject' => $g['subject'] ?? '?',
                        'score' => $g['score'],
                        'max' => $g['max_score'],
                    ]),
                ]);
            }
        }

        $me = $request->attributes->get('me');

        // ── Tenant isolation ────────────────────────────────────────
        // 1. Class must belong to this school.
        $classRow = SchoolClass::where('id', $data['class_id'])
            ->where('school_id', $me->school_id)
            ->first();
        if (! $classRow) {
            abort(403);
        }

        // 2. Student must belong to this school AND to that class — no
        // cross-class mixups (a student from 4A graded under 4B's class avg
        // would corrupt the average for the actual class).
        $student = Student::where('id', $data['student_id'])
            ->where('school_id', $me->school_id)
            ->where('class_id', $data['class_id'])
            ->first();
        if (! $student) {
            abort(404);
        }

        // 3. Teacher access + per-subject scope.
        if (! $me->isPrincipal()) {
            $teacherClass = $me->classes()->where('classes.id', $data['class_id'])->first();
            if (! $teacherClass) {
                abort(403);
            }

            // If the teacher has explicit subjects assigned for this class,
            // every grade row must be in that list. Empty/null means the
            // teacher can grade any subject in that class.
            $assigned = $teacherClass->pivot->subjects;
            if (is_string($assigned)) {
                $assigned = json_decode($assigned, true);
            }
            if (is_array($assigned) && count($assigned)) {
                $allowed = array_map('mb_strtolower', array_filter(array_map('trim', $assigned)));
                foreach ($data['grades'] as $g) {
                    if (! in_array(mb_strtolower($g['subject']), $allowed, true)) {
                        return back()
                            ->with('error', __('grades.error.subjectNotAllowed', ['subject' => $g['subject']]))
                            ->withInput();
                    }
                }
            }
        }

        $school = $me->school;

        // Term suffix is appended to the SMS so parents know which term/period
        // a grade is for. Empty when no term was entered.
        $termValue = trim((string) ($data['term'] ?? ''));
        $termSuffix = $termValue === ''
            ? ''
            : ($student->parent_language === 'am'
                ? " ({$termValue})"
                : " ({$termValue})");

        // Double-tap guard. Two POSTs of the same sheet would otherwise
        // store every grade twice (skewing the class average) and text the
        // parent twice. The lock serialises saves for this student; an
        // identical submission by the same teacher within 60s is treated
        // as already saved.
        $lock = Cache::lock('grade-save:'.$data['student_id'], 15);
        $lock->block(5);
        try {
            $recent = Grade::where('student_id', $data['student_id'])
                ->where('recorded_by', $me->id)
                ->where('created_at', '>=', now()->subSeconds(60))
                ->get(['subject', 'score', 'max_score', 'term'])
                ->map(fn ($r) => self::gradeKey($r->subject, $r->score, $r->max_score, $r->term));
            $submitted = collect($data['grades'])
                ->map(fn ($g) => self::gradeKey($g['subject'], $g['score'], $g['max_score'], $data['term'] ?? null));
            if ($submitted->diff($recent)->isEmpty()) {
                return back()->with('toast', __('grades.toast.alreadySaved'));
            }

            $this->insertGrades($data, $me);
        } finally {
            $lock->release();
        }

        // SMS: bundle if 2+, tone-aware if 1.
        if (count($data['grades']) === 1) {
            $g = $data['grades'][0];
            $pct = ($g['score'] / $g['max_score']) * 100;
            $template = $pct < 50 ? 'grade_low' : ($pct >= 90 ? 'grade_excellent' : 'grade_result');

            // Class average is only meaningful with 3+ data points. Below
            // that, "Class avg: 89" is just the same kid's score and reads
            // as nonsense to parents — so we omit the phrase entirely.
            // Same term and current class members only — averaging every
            // grade ever recorded for the subject mixed past terms and
            // children who have since moved on.
            $row = Grade::where('grades.class_id', $data['class_id'])
                ->where('grades.subject', $g['subject'])
                ->when($termValue !== '', fn ($q) => $q->where('grades.term', $termValue))
                ->join('students', 'students.id', '=', 'grades.student_id')
                ->where('students.class_id', $data['class_id'])
                ->where('students.is_active', true)
                ->selectRaw('count(*) as cnt, avg(grades.score * 100.0 / grades.max_score) as a')
                ->first();
            $count = (int) ($row->cnt ?? 0);
            $classAvg = (int) round((float) ($row->a ?? 0));
            $classAvgSuffix = $count >= 3
                ? ($student->parent_language === 'am'
                    ? " የክፍሉ አማካኝ: {$classAvg}።"
                    : " Class avg: {$classAvg}.")
                : '';

            $smsResult = $sms->send(
                $me->school_id,
                $student->parent_name,
                $student->parent_phone,
                $template,
                [
                    'childName' => $student->name,
                    'score' => $g['score'],
                    'maxScore' => $g['max_score'],
                    'subject' => Subjects::localize($g['subject'], $student->parent_language),
                    'classAvgSuffix' => $classAvgSuffix,
                    'termSuffix' => $termSuffix,
                    'schoolName' => $school->name,
                ],
                $student->parent_language,
                $student->id,
                $me->id,
            );

            // Surface the SMS gate outcome. The grade IS saved either way —
            // three branches:
            //   ok+deferred → "parent gets it tonight at 17:00" (evening-push)
            //   ok          → "parent got it just now"
            //   not ok      → "saved, no SMS, here's why" (cooldown / cap / etc.)
            $deferred = ! empty($smsResult['deferred']);

            return back()->with('toast', match (true) {
                $deferred => __('grades.toast.singleSavedDeferred', [
                    'name' => $student->name,
                    'score' => $g['score'],
                    'max' => $g['max_score'],
                    'time' => SmsService::nextEveningOpenLabel(),
                ]),
                $smsResult['ok'] => __('grades.toast.singleSaved', [
                    'name' => $student->name,
                    'score' => $g['score'],
                    'max' => $g['max_score'],
                ]),
                default => __('grades.toast.singleSavedNoSms', [
                    'name' => $student->name,
                    'score' => $g['score'],
                    'max' => $g['max_score'],
                    'reason' => $smsResult['error'] ?? __('grades.toast.smsUnsent'),
                ]),
            });
        }

        // Bundled summary
        $entries = collect($data['grades'])->map(fn ($g) => Subjects::localize($g['subject'], $student->parent_language).
            " {$g['score']}/{$g['max_score']}"
        )->implode(', ');

        $totalPct = collect($data['grades'])->sum(fn ($g) => ($g['score'] / $g['max_score']) * 100);
        $avgPct = (int) round($totalPct / count($data['grades']));

        $smsResult = $sms->send(
            $me->school_id,
            $student->parent_name,
            $student->parent_phone,
            'grade_summary',
            [
                'childName' => $student->name,
                'entries' => $entries,
                'averagePct' => $avgPct,
                'termSuffix' => $termSuffix,
                'schoolName' => $school->name,
            ],
            $student->parent_language,
            $student->id,
            $me->id,
        );

        $deferred = ! empty($smsResult['deferred']);

        return back()->with('toast', match (true) {
            $deferred => __('grades.toast.bundledSavedDeferred', [
                'name' => $student->name,
                'count' => count($data['grades']),
                'time' => SmsService::nextEveningOpenLabel(),
            ]),
            $smsResult['ok'] => __('grades.toast.bundledSaved', [
                'name' => $student->name,
                'count' => count($data['grades']),
            ]),
            default => __('grades.toast.bundledSavedNoSms', [
                'name' => $student->name,
                'count' => count($data['grades']),
                'reason' => $smsResult['error'] ?? __('grades.toast.smsUnsent'),
            ]),
        });
    }

    private static function gradeKey(string $subject, $score, $maxScore, ?string $term): string
    {
        return mb_strtolower(trim($subject)).'|'.(float) $score.'|'.(float) $maxScore.'|'.trim((string) $term);
    }

    private function insertGrades(array $data, $me): void
    {
        DB::transaction(function () use ($data, $me) {
            foreach ($data['grades'] as $g) {
                Grade::create([
                    'id' => (string) Str::uuid(),
                    'student_id' => $data['student_id'],
                    'class_id' => $data['class_id'],
                    'subject' => $g['subject'],
                    'score' => $g['score'],
                    'max_score' => $g['max_score'],
                    'term' => $data['term'] ?? null,
                    'recorded_by' => $me->id,
                ]);
            }
        });
    }
}

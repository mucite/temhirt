<?php

namespace App\Http\Controllers;

use App\Http\Requests\InviteTeacherRequest;
use App\Http\Requests\ResubmitKycRequest;
use App\Mail\NewSchoolSignup;
use App\Models\Holiday;
use App\Models\Invite;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Session as SessionRow;
use App\Models\User;
use App\Services\BillingGate;
use App\Services\SmsService;
use App\Support\EthiopianDate;
use App\Support\EthiopianPhone;
use App\Support\PasswordAttemptLimiter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class SettingsController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->attributes->get('me');

        // Surface billing status on the Settings landing for principals,
        // so a trial-ending or near-cap warning lands without forcing
        // them to deep-click into settings/billing first. Teachers don't
        // see it (no permission to act on it anyway).
        $billing = $me->isPrincipal()
            ? BillingGate::status($me->school_id)
            : null;

        return view('settings.index', compact('billing'));
    }

    /** Account ─────────────────────────────────────────── */
    public function account(Request $request)
    {
        return view('settings.account');
    }

    public function updateAccount(Request $request, SmsService $sms)
    {
        $me = $request->attributes->get('me');

        // Phone normalisation has to happen before validation so a "0911 234
        // 567" or "+251911234567" submission matches the canonical pattern
        // the rule below expects. Mirrors the signup-flow behaviour.
        if ($me->isPrincipal() && $request->input('phone')) {
            $normalized = EthiopianPhone::normalize((string) $request->input('phone'));
            if ($normalized) {
                $request->merge(['phone' => $normalized]);
            }
        }

        // Identity-affecting fields (name + email + phone) are principal-only.
        // For teachers, all three are read-only on the form and silently
        // ignored on submit — only the principal can rename or rotate a
        // teacher's login / contact. Closes two impersonation/abuse paths:
        //   - "departing teacher reroutes their own login" (email/phone)
        //   - "teacher renames to look like the principal" (name)
        $rules = [
            'current_password' => 'nullable|string',
            // `confirmed` pairs with `new_password_confirmation` field — typo
            // protection. Without it a single mistype on a password change
            // bricks the account until the user runs the SMS reset flow.
            'new_password' => ['nullable', 'string', 'confirmed', Password::defaults()],
        ];
        if ($me->isPrincipal()) {
            $rules['name'] = 'required|string|max:255';
            $rules['email'] = 'required|email|max:320|unique:users,email,'.$me->id.',id';
            // Phone is required for principals — they're the school's
            // billing/legal contact and the recovery channel for the
            // OTP flow. Pattern matches signup; normalisation above
            // accepts whatever shape the principal types.
            $rules['phone'] = 'required|regex:'.EthiopianPhone::PATTERN;
        }
        $data = $request->validate($rules);

        // Capture pre-patch identity values so the security-alert SMS at
        // the end of the method goes to the OLD phone (if a session was
        // stolen and the attacker just rotated phone, we still reach the
        // legitimate owner) and lists every field that actually changed.
        $oldPhone = $me->phone;
        $oldEmail = $me->email;
        $oldName = $me->name;
        $changed = [];

        // Per-account lockout on current_password re-entry. A stolen-
        // session attacker grinding the password against this form hits
        // the same threshold as the login flow. Bucket key is 'acct' —
        // separate from 'login' so a lockout here doesn't lock the
        // legitimate owner out of logging back in. Refuse the whole
        // submission while locked: an attacker mid-grind can't sneak
        // an identity-change through during the cool-down.
        if (($acctWait = PasswordAttemptLimiter::lockoutSeconds('acct', $oldEmail)) !== null) {
            return back()->with('error', __('auth.login.lockedOut', [
                'minutes' => max(1, (int) ceil($acctWait / 60)),
            ]))->withInput();
        }
        $providedPw = $data['current_password'] ?? null;
        $pwOk = $providedPw && Hash::check($providedPw, $me->password_hash);

        $patch = [];
        // Name change for principals: same friction as email/phone. The
        // attacker who has a session cookie + known password can otherwise
        // silently rename to look like the legit owner; locking it behind
        // current-password re-entry forces them to actually have the
        // password (not just a stolen session) and gives the legit owner
        // the SMS alert below as a tripwire.
        if ($me->isPrincipal() && isset($data['name']) && $data['name'] !== $me->name) {
            if (! $pwOk) {
                PasswordAttemptLimiter::hit('acct', $oldEmail);

                return back()->with('error', __('set.account.nameNeedsPw'))->withInput();
            }
            $patch['name'] = $data['name'];
            $changed[] = 'name';
        }

        // Email change for principals: require current password re-entry
        // (same friction as the password change flow). Skip the check when
        // the email is unchanged — saving the form with no email edit
        // shouldn't ask for the password.
        if ($me->isPrincipal() && isset($data['email'])) {
            $newEmail = strtolower($data['email']);
            if ($newEmail !== strtolower($me->email)) {
                if (! $pwOk) {
                    PasswordAttemptLimiter::hit('acct', $oldEmail);

                    return back()->with('error', __('set.account.emailNeedsPw'))->withInput();
                }
                // Changing the email invalidates any prior verification —
                // the principal must re-prove the new address binds to a
                // real phone before paid features unlock.
                $patch['email'] = $newEmail;
                $patch['email_verified_at'] = null;
                $patch['phone_verified_at'] = null;
                $changed[] = 'email';
            }
        }

        // Phone change for principals: same friction as email — require
        // current password re-entry, reset phone_verified_at so the
        // principal goes through the OTP flow before paid features that
        // depend on a verified phone (KYC paths, billing notifications)
        // resume. Skip the password check + verification reset when
        // the value is unchanged.
        if ($me->isPrincipal() && isset($data['phone'])) {
            if ($data['phone'] !== $me->phone) {
                if (! $pwOk) {
                    PasswordAttemptLimiter::hit('acct', $oldEmail);

                    return back()->with('error', __('set.account.phoneNeedsPw'))->withInput();
                }
                $patch['phone'] = $data['phone'];
                $patch['phone_verified_at'] = null;
                $changed[] = 'phone';
            }
        }

        if (! empty($data['new_password'])) {
            if (! $pwOk) {
                PasswordAttemptLimiter::hit('acct', $oldEmail);

                return back()->with('error', __('set.account.wrongPw'));
            }
            // Reject "new == current" so the form doesn't silently no-op
            // when the user leaves the same password in both fields.
            if (Hash::check($data['new_password'], $me->password_hash)) {
                return back()->with('error', __('set.account.pwSame'));
            }
            $patch['password_hash'] = Hash::make($data['new_password']);
            $changed[] = 'password';
            // Boot every OTHER session out — if a session was stolen, this
            // is the owner's chance to lock the attacker out by rotating
            // the password. Keep the current session alive so the user
            // doesn't get logged out of the form they just submitted.
            // Sessions table uses the cookie value as primary key 'id',
            // not a separate 'token' column.
            $currentSessionId = $request->cookie('tmh_session');
            if ($currentSessionId) {
                SessionRow::where('user_id', $me->id)
                    ->where('id', '!=', $currentSessionId)
                    ->delete();
            }
        }

        // Guard against the no-op save (e.g. teacher hits "Save" without
        // touching anything, or a principal re-submits identical values
        // for every field). Empty UPDATE … SET WHERE id=? is a SQL syntax
        // error on most drivers — Eloquent doesn't trim it for us.
        if (! empty($patch)) {
            User::where('id', $me->id)->update($patch);
        }

        // Only a correct password clears the counter. Clearing on a no-op
        // save let a stolen session reset the lockout between guesses.
        if ($pwOk) {
            PasswordAttemptLimiter::clear('acct', $oldEmail);
        }

        // Security tripwire: any sensitive change pings the OLD phone with
        // a "this just changed, call us if it wasn't you" SMS. Goes to
        // the pre-change phone on purpose — if the attacker just rotated
        // it, the legitimate owner still gets the alert. Bypasses quiet
        // hours (account_changed is in QUIET_HOURS_BYPASS_TEMPLATES) so
        // an after-hours takeover doesn't sit silent until 06:00. Best-
        // effort: gateway failures must not unwind the save.
        if (! empty($changed) && $oldPhone) {
            $whatLabels = array_map(fn ($k) => __('set.account.what.'.$k), $changed);
            $what = implode(', ', $whatLabels);
            $schoolName = $me->school instanceof School ? $me->school->name : '';
            try {
                $sms->send(
                    $me->school_id,
                    $oldName,
                    $oldPhone,
                    'account_changed',
                    [
                        'name' => $oldName,
                        'what' => $what,
                        'schoolName' => $schoolName,
                        'supportPhone' => (string) config('services.support.phone', ''),
                    ],
                    app()->getLocale() === 'en' ? 'en' : 'am',
                    null,
                    $me->id,
                );
            } catch (\Throwable $e) {
                Log::warning('[ACCOUNT-CHANGED ALERT] failed', [
                    'user_id' => $me->id,
                    'changed' => $changed,
                    'err' => $e->getMessage(),
                ]);
            }

        }

        return back()->with('toast', __('common.saved'));
    }

    /** School profile ──────────────────────────────────── */
    public function school(Request $request)
    {
        $me = $request->attributes->get('me');
        // Upcoming + recent holidays. We surface this year's planner only —
        // showing five-year-old "Easter 2021" rows is just clutter. Past
        // holidays are kept in the DB for audit; just hidden in the UI.
        $holidays = Holiday::where('school_id', $me->school_id)
            ->where('date', '>=', now()->subDays(30)->toDateString())
            ->orderBy('date')
            ->get();

        // Ethiopian-calendar bits for the holiday picker. Same shape the
        // announcements composer uses, so the date UX is identical
        // everywhere principals enter dates.
        [$ecY, $ecM, $ecD] = EthiopianDate::nowEc();
        $ecMonths = EthiopianDate::monthNames(app()->getLocale());
        $ecYears = range($ecY, $ecY + 2);

        return view('settings.school', compact('holidays', 'ecY', 'ecM', 'ecD', 'ecMonths', 'ecYears'));
    }

    /** Add a single holiday. Principal-only (route is in the principal group). */
    public function addHoliday(Request $request)
    {
        $data = $request->validate([
            'ec_year' => 'required|integer|min:1900|max:2100',
            'ec_month' => 'required|integer|min:1|max:13',
            'ec_day' => 'required|integer|min:1|max:30',
            'name' => 'nullable|string|max:100',
        ]);
        $me = $request->attributes->get('me');

        // Convert the Ethiopian-calendar input to the Gregorian YYYY-MM-DD
        // we store. Throws if the (y,m,d) triple isn't a real EC date
        // (e.g. Pagumē 7 in a non-leap year); catch + return a friendly
        // message so the principal doesn't see a 500.
        try {
            $gregorianDate = EthiopianDate::toGregorianIso(
                (int) $data['ec_year'], (int) $data['ec_month'], (int) $data['ec_day']
            );
        } catch (\Throwable $e) {
            return back()->with('error', __('set.school.holidays.invalidDate'));
        }

        // Refuse past dates. The dropdowns hide them already; this is the
        // server backstop in case a crafted POST sneaks one through. Today
        // is allowed — a principal might add today's holiday at 7:30am
        // before the day starts.
        if ($gregorianDate < now()->toDateString()) {
            return back()->with('error', __('set.school.holidays.pastDate'));
        }

        // Idempotent on duplicate (school_id, date) — the unique index
        // would throw, so we updateOrCreate instead. Keeps the UX sane
        // when a principal pastes in a year planner with overlaps.
        Holiday::updateOrCreate(
            ['school_id' => $me->school_id, 'date' => $gregorianDate],
            ['id' => (string) Str::uuid(), 'name' => $data['name'] ?? null],
        );

        return back()->with('toast', __('set.school.holidays.toast.added'));
    }

    public function removeHoliday(Request $request, string $holiday)
    {
        $me = $request->attributes->get('me');
        // School scoping comes from the BelongsToSchool global scope, but
        // the explicit where('school_id') belt-and-braces against any
        // request that runs outside TenantContext.
        Holiday::where('id', $holiday)
            ->where('school_id', $me->school_id)
            ->delete();

        return back()->with('toast', __('set.school.holidays.toast.removed'));
    }

    public function updateSchool(Request $request)
    {
        // Normalize the phone before validation so any reasonable Ethiopian
        // shape (0911..., 911..., +251 911...) is accepted, then enforce the
        // canonical 0XXXXXXXXX pattern. Mirrors the signup flow exactly so
        // there's only one valid persisted shape across the schema.
        if ($raw = $request->input('phone')) {
            $n = EthiopianPhone::normalize($raw);
            if ($n) {
                $request->merge(['phone' => $n]);
            }
        }

        // sms_sender is intentionally NOT in this list — schools can't set
        // their own sender from the UI. The sender ID has to be registered
        // and approved with the SMS provider first; only platform staff can
        // set the column once that approval is in hand.
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|regex:'.EthiopianPhone::PATTERN,
            'address' => 'nullable|string|max:255',
            'saturday_class' => 'nullable|boolean',
        ]);

        // Translate the single Saturday toggle into the class_days array
        // we still store internally. Mon-Fri is always on; Saturday is
        // added when the principal flips the switch. Sunday is universally
        // off (matches the hardcoded SMS quiet-hour rule).
        $hasSaturday = $request->boolean('saturday_class');
        $data['class_days'] = $hasSaturday ? [1, 2, 3, 4, 5, 6] : [1, 2, 3, 4, 5];
        unset($data['saturday_class']); // not a column

        School::where('id', $request->attributes->get('me')->school_id)->update($data);

        return back()->with('toast', __('common.saved'));
    }

    /**
     * Principal-driven KYC resubmit. After a super-admin rejects a school,
     * the principal sees the reason on /settings/billing and an editable
     * KYC section on /settings/school. This endpoint accepts the corrected
     * fields, flips kyc_status from 'rejected' back to 'pending', appends
     * a line to the kyc_notes audit trail, and pages the founder so the
     * next review can happen quickly. Only valid when the school is
     * currently 'rejected' — verified schools never need to resubmit, and
     * 'pending' schools just have to wait.
     */
    public function resubmitKyc(ResubmitKycRequest $request)
    {
        $me = $request->attributes->get('me');
        $school = $me->school;

        // State gate stays in the controller — Form Requests don't see
        // the school row at validation time, and "not in rejected state"
        // wants a friendly back()->with('error') redirect, not a 422.
        if ($school->kyc_status !== 'rejected') {
            return back()->with('error', __('set.school.kyc.error.notRejected'));
        }

        $data = $request->validated();

        $stamp = now()->format('Y-m-d H:i');
        $line = "[{$stamp}] resubmitted by {$me->name}";
        if (! empty($data['note'])) {
            $line .= ': '.$data['note'];
        }
        $newNotes = $school->kyc_notes
            ? trim($school->kyc_notes).PHP_EOL.$line
            : $line;

        School::where('id', $school->id)->update([
            'name' => $data['name'],
            'license_number' => $data['license_number'],
            'region' => $data['region'],
            'city' => $data['city'],
            'address' => $data['address'] ?? null,
            'kyc_status' => 'pending',
            'kyc_verified_at' => null,
            'kyc_verified_by' => null,
            'kyc_notes' => $newNotes,
        ]);

        // Best-effort founder email so the principal isn't waiting in
        // limbo. Mirrors AuthController::notifyAdminOfSignup — same
        // mailable since the verifier sees the same /admin/schools queue
        // regardless of whether it's a fresh signup or a resubmit.
        // Failure here must not block the resubmit.
        $adminEmail = (string) config('services.support.email', '');
        if ($adminEmail !== '') {
            try {
                Mail::to($adminEmail)->send(new NewSchoolSignup(School::findOrFail($school->id), $me, resubmit: true));
            } catch (\Throwable $e) {
                Log::warning('[ADMIN ALERT] resubmit notify failed', ['err' => $e->getMessage()]);
            }
        }

        return redirect()->route('settings.school')
            ->with('toast', __('set.school.kyc.toast.resubmitted'));
    }

    /** Structure (grade levels + sections) ─────────────── */
    public function structure(Request $request)
    {
        $me = $request->attributes->get('me');

        // If the school hasn't saved an explicit list yet, derive what's
        // already in use from existing classes — so the page shows reality
        // instead of an empty form. Saving then promotes it to a real config.
        $gradeLevels = $me->school->effectiveGradeLevels();
        $sections = $me->school->hasCustomSections() ? $me->school->effectiveSections() : [];

        if (empty($gradeLevels) || empty($sections)) {
            $existing = SchoolClass::where('school_id', $me->school_id)->get(['name', 'grade_level']);

            if (empty($gradeLevels)) {
                $gradeLevels = $existing
                    ->pluck('grade_level')
                    ->filter(fn ($g) => trim((string) $g) !== '')
                    ->map(fn ($g) => trim((string) $g))
                    ->unique()
                    ->sort(fn ($a, $b) => is_numeric($a) && is_numeric($b) ? ((int) $a <=> (int) $b) : strcmp($a, $b))
                    ->values()
                    ->all();
            }

            if (empty($sections)) {
                // Infer sections from class names like "Grade 4A", "5B", "1 - C".
                // Anything trailing the grade level is captured as the section.
                $sections = $existing
                    ->map(function ($c) {
                        if (preg_match('/([A-Za-z])\s*$/u', trim((string) $c->name), $m)) {
                            return strtoupper($m[1]);
                        }

                        return null;
                    })
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();
                if (empty($sections)) {
                    $sections = ['A', 'B'];
                }
            }
        }

        return view('settings.structure', [
            'gradeLevels' => $gradeLevels,
            'sections' => $sections,
            'hasCustomGrades' => $me->school->hasCustomGradeLevels(),
            'hasCustomSections' => $me->school->hasCustomSections(),
            'classCount' => SchoolClass::where('school_id', $me->school_id)->count(),
        ]);
    }

    public function updateStructure(Request $request)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $data = $request->validate([
            'grade_levels' => 'nullable|array|max:20',
            'grade_levels.*' => 'required|string|max:16',
            'sections' => 'nullable|array|max:20',
            'sections.*' => 'required|string|max:8',
        ]);

        $clean = function (array $list, callable $key) {
            return collect($list)
                ->map(fn ($v) => trim($v))
                ->filter(fn ($v) => $v !== '')
                ->unique($key)
                ->values()
                ->all();
        };

        $grades = $clean($data['grade_levels'] ?? [], fn ($g) => $g);
        $sections = $clean($data['sections'] ?? [], fn ($s) => mb_strtoupper($s));

        // Sort grades naturally so "10" comes after "9", and sections alphabetically.
        usort($grades, fn ($a, $b) => is_numeric($a) && is_numeric($b) ? ((int) $a <=> (int) $b) : strcmp($a, $b));
        sort($sections);

        School::where('id', $me->school_id)->update([
            'grade_levels' => empty($grades) ? null : $grades,
            'sections' => empty($sections) ? null : $sections,
        ]);

        return back()->with('toast', __('common.saved'));
    }

    /** Subjects (per-grade-level grading list) ─────────── */
    public function subjects(Request $request)
    {
        $me = $request->attributes->get('me');

        // Distinct grade levels the school actually uses (from existing classes).
        // Only show editor sections for grades that have at least one class —
        // there's no point editing subjects for grades the school doesn't teach.
        $gradeLevels = SchoolClass::where('school_id', $me->school_id)
            ->whereNotNull('grade_level')
            ->where('grade_level', '!=', '')
            ->distinct()
            ->orderBy('grade_level')
            ->pluck('grade_level')
            ->all();

        $saved = is_array($me->school->subjects) ? $me->school->subjects : [];
        // Build [gradeLevel => list] for the view, falling back to platform
        // defaults so each grade starts with a sensible seed.
        $subjectsByGrade = [];
        foreach ($gradeLevels as $g) {
            $subjectsByGrade[$g] = $me->school->effectiveSubjects($g);
        }

        return view('settings.subjects', [
            'gradeLevels' => $gradeLevels,
            'subjectsByGrade' => $subjectsByGrade,
            'savedRaw' => $saved,
        ]);
    }

    public function updateSubjects(Request $request)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $data = $request->validate([
            'subjects' => 'required|array|min:1',
            'subjects.*' => 'required|array|min:1|max:30',
            'subjects.*.*' => 'required|string|min:1|max:60',
        ]);

        // Per-grade trim + dedupe (case-insensitive) + drop empties. Empty
        // grades are dropped so the JSON only carries grades that actually
        // have a saved list.
        $clean = [];
        foreach ($data['subjects'] as $grade => $list) {
            $cleaned = collect($list)
                ->map(fn ($s) => trim($s))
                ->filter(fn ($s) => $s !== '')
                ->unique(fn ($s) => mb_strtolower($s))
                ->values()
                ->all();
            if (! empty($cleaned)) {
                $clean[(string) $grade] = $cleaned;
            }
        }

        if (empty($clean)) {
            return back()->with('error', __('set.subjects.error.empty'));
        }

        // Catalog write + orphan sweep run in one transaction so the
        // teacher_classes pivot can never reference subjects that aren't
        // on the catalog. Subjects on teacher_classes are stored as a
        // JSON array of name strings (no FK), and the GradesController
        // picker intersects that against the school list — so a removed
        // or renamed subject would otherwise linger as orphan data and,
        // in the worst case (all of a teacher's subjects removed), the
        // GradesController fallback would surface the stale list to the
        // teacher. Pruning at write-time keeps the pivot clean.
        DB::transaction(function () use ($me, $clean) {
            School::where('id', $me->school_id)->update(['subjects' => $clean]);
            $this->pruneOrphanTeacherSubjects($me->school_id);
        });

        return back()->with('toast', __('common.saved'));
    }

    /**
     * Drop teacher_classes.subjects entries that are no longer on the
     * school's catalog for the class's grade. Empties become NULL ("no
     * explicit restriction"), so the teacher inherits the school's
     * current list at read time instead of getting locked out.
     *
     * Allowed lists are memoized per grade so a school with many classes
     * at the same grade only computes effectiveSubjects() once each.
     */
    private function pruneOrphanTeacherSubjects(string $schoolId): void
    {
        $school = School::find($schoolId);
        if ($school === null) {
            return;
        }

        $rows = DB::table('teacher_classes')
            ->join('classes', 'classes.id', '=', 'teacher_classes.class_id')
            ->where('classes.school_id', $schoolId)
            ->whereNotNull('teacher_classes.subjects')
            ->select(
                'teacher_classes.teacher_id',
                'teacher_classes.class_id',
                'teacher_classes.subjects',
                'classes.grade_level',
            )
            ->get();

        foreach ($rows as $row) {
            $current = is_string($row->subjects) ? json_decode($row->subjects, true) : $row->subjects;
            if (! is_array($current) || empty($current)) {
                continue;
            }

            $pruned = $school->filterToCatalog($row->grade_level, $current);
            if ($pruned === $current) {
                continue;   // unchanged — skip the write
            }

            DB::table('teacher_classes')
                ->where('teacher_id', $row->teacher_id)
                ->where('class_id', $row->class_id)
                ->update(['subjects' => empty($pruned) ? null : json_encode($pruned)]);
        }
    }

    /** Classes ──────────────────────────────────────────── */
    public function classes(Request $request)
    {
        $me = $request->attributes->get('me');
        $classes = SchoolClass::where('school_id', $me->school_id)
            ->orderBy('name')
            ->get();
        $counts = DB::table('students')
            ->whereIn('class_id', $classes->pluck('id'))
            ->where('is_active', 1)
            ->selectRaw('class_id, count(*) as c')
            ->groupBy('class_id')
            ->pluck('c', 'class_id');
        $classes->each(fn ($c) => $c->student_count = (int) ($counts[$c->id] ?? 0));

        return view('settings.classes', [
            'classes' => $classes,
            'gradeLevels' => $this->classGradeOptions($me->school),
            'sections' => $me->school->effectiveSections(),
            // The grade list is the school's own once it has saved one; until then a default 1–12, so
            // the form is always the guided one. The free-text form it replaces is how a class came to
            // be "Grade 4a" with grade 12, or no grade at all.
            'usingDefaultGrades' => ! $me->school->hasCustomGradeLevels(),
        ]);
    }

    /** The grades a class may be put in: the school's own list, or 1–12 until it has one. */
    private function classGradeOptions($school): array
    {
        $own = $school->effectiveGradeLevels();

        return ! empty($own) ? $own : array_map('strval', range(1, 12));
    }

    /**
     * Grade and section, checked against the school's lists, with the name built here.
     *
     * The name used to arrive as a hidden input — or, without a saved structure, as free text beside
     * an unrelated optional grade box — so nothing tied "Grade 4A" to grade 4. It is derived now, and
     * a grade outside the school's list is refused rather than stored.
     *
     * @return array{name:string,grade_level:string,section:string}
     */
    private function validatedClass(Request $request): array
    {
        $school = $request->attributes->get('me')->school;
        $data = $request->validate([
            'grade_level' => ['required', 'string', Rule::in($this->classGradeOptions($school))],
            // Any short letter/number label, uppercased: the school's own list, or one typed with
            // "Other" for a section it has not listed. Empty for a grade taught as one class.
            'section' => ['nullable', 'string', 'max:8', 'regex:/^[A-Za-z0-9]+$/'],
        ]);
        $section = strtoupper(trim((string) ($data['section'] ?? '')));

        return [
            'name' => SchoolClass::nameFor($data['grade_level'], $section),
            'grade_level' => $data['grade_level'],
            'section' => $section,
        ];
    }

    /** Whether another class in this school already has this grade and section. */
    private function classExists(string $schoolId, array $data, ?string $except = null): bool
    {
        return SchoolClass::where('school_id', $schoolId)
            ->where('normalized_key', SchoolClass::keyFor($data['grade_level'], $data['section']))
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->exists();
    }

    public function storeClass(Request $request)
    {
        $data = $this->validatedClass($request);
        $schoolId = $request->attributes->get('me')->school_id;

        if ($this->classExists($schoolId, $data)) {
            return back()->withInput()->with('error', __('set.classes.duplicate', ['name' => $data['name']]));
        }
        try {
            SchoolClass::create(['id' => (string) Str::uuid(), 'school_id' => $schoolId, ...$data]);
        } catch (UniqueConstraintViolationException) {
            // Two requests for the same class at once — a double tap, two tabs. The check above saw
            // neither; the index caught the second.
            return back()->withInput()->with('error', __('set.classes.duplicate', ['name' => $data['name']]));
        }

        return back()->with('toast', __('common.saved'));
    }

    public function updateClass(Request $request, string $class)
    {
        $data = $this->validatedClass($request);
        $schoolId = $request->attributes->get('me')->school_id;
        $row = SchoolClass::where('id', $class)->where('school_id', $schoolId)->firstOrFail();

        if ($this->classExists($schoolId, $data, $row->id)) {
            return back()->with('error', __('set.classes.duplicate', ['name' => $data['name']]));
        }
        try {
            // Through the model, not a query update, so the section and key are kept in step.
            $row->fill($data)->save();
        } catch (UniqueConstraintViolationException) {
            return back()->with('error', __('set.classes.duplicate', ['name' => $data['name']]));
        }

        return back()->with('toast', __('common.saved'));
    }

    public function deleteClass(Request $request, string $class)
    {
        $row = SchoolClass::where('id', $class)
            ->where('school_id', $request->attributes->get('me')->school_id)
            ->firstOrFail();
        if ($row->students()->where('is_active', true)->exists()) {
            return back()->with('error', __('set.classes.hasStudents'));
        }
        // students, attendance and grades all cascade from classes. An
        // "empty" class can still hold archived students and years of
        // attendance and grade history (children moved up keep rows under
        // their old class) — deleting it would wipe that record silently.
        $hasHistory = $row->students()->exists()
            || DB::table('attendance')->where('class_id', $row->id)->exists()
            || DB::table('grades')->where('class_id', $row->id)->exists();
        if ($hasHistory) {
            return back()->with('error', __('set.classes.hasHistory'));
        }
        $row->delete();

        return back()->with('toast', __('common.deleted'));
    }

    /** Teachers ─────────────────────────────────────────── */
    public function teachers(Request $request)
    {
        $me = $request->attributes->get('me');
        $teachers = User::where('school_id', $me->school_id)->orderBy('name')->get();

        $assignments = DB::table('teacher_classes')
            ->join('classes', 'classes.id', '=', 'teacher_classes.class_id')
            ->whereIn('teacher_classes.teacher_id', $teachers->pluck('id'))
            ->select('teacher_classes.teacher_id', 'teacher_classes.is_primary', 'teacher_classes.subjects',
                'classes.id as class_id', 'classes.name as class_name', 'classes.grade_level')
            ->get()->groupBy('teacher_id');

        $teachers->each(function ($t) use ($assignments) {
            $t->classes = $assignments->get($t->id, collect())->map(function ($a) {
                $subj = is_string($a->subjects) ? json_decode($a->subjects, true) : $a->subjects;

                return [
                    'id' => $a->class_id,
                    'name' => $a->class_name,
                    'gradeLevel' => $a->grade_level,
                    'isPrimary' => (bool) $a->is_primary,
                    'subjects' => is_array($subj) ? array_values($subj) : [],
                ];
            })->values();
        });

        $invites = Invite::where('school_id', $me->school_id)
            ->whereNull('accepted_at')
            ->whereNull('cancelled_at')
            ->get();
        $classes = SchoolClass::where('school_id', $me->school_id)->orderBy('name')->get();

        // School-wide subject map keyed by grade level — fed to the assignment
        // editor so the picker shows the right list per class.
        $schoolSubjectsByGrade = [];
        foreach ($classes as $c) {
            $g = $c->grade_level ?? null;
            if ($g !== null && ! isset($schoolSubjectsByGrade[$g])) {
                $schoolSubjectsByGrade[$g] = $me->school->effectiveSubjects($g);
            }
        }

        return view('settings.teachers', compact('teachers', 'invites', 'classes', 'schoolSubjectsByGrade'));
    }

    public function updateTeacherAssignments(Request $request, string $teacher)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $target = User::where('id', $teacher)->where('school_id', $me->school_id)->firstOrFail();

        $data = $request->validate([
            // Assignments[classId] = ['is_primary' => bool, 'subjects' => [array]]
            'assignments' => 'nullable|array',
            'assignments.*.subjects' => 'nullable|array',
            'assignments.*.subjects.*' => 'string|max:60',
            'assignments.*.is_primary' => 'nullable|boolean',
        ]);

        $valid = SchoolClass::where('school_id', $me->school_id)
            ->whereIn('id', array_keys($data['assignments'] ?? []))
            ->pluck('id')->all();

        DB::transaction(function () use ($target, $data, $valid) {
            // Remove rows for any class no longer in the submitted set.
            DB::table('teacher_classes')
                ->where('teacher_id', $target->id)
                ->whereNotIn('class_id', $valid)
                ->delete();

            foreach ($valid as $classId) {
                $row = $data['assignments'][$classId] ?? [];
                $subjects = collect($row['subjects'] ?? [])
                    ->map(fn ($s) => trim($s))
                    ->filter(fn ($s) => $s !== '')
                    ->unique(fn ($s) => mb_strtolower($s))
                    ->values()->all();

                DB::table('teacher_classes')->updateOrInsert(
                    ['teacher_id' => $target->id, 'class_id' => $classId],
                    [
                        'is_primary' => ! empty($row['is_primary']),
                        'subjects' => empty($subjects) ? null : json_encode($subjects),
                        'created_at' => now(),
                    ],
                );
            }
        });

        return back()->with('toast', __('common.saved'));
    }

    public function inviteTeacher(InviteTeacherRequest $request)
    {
        $data = $request->validated();
        $me = $request->attributes->get('me');

        if (User::where('school_id', $me->school_id)->where('email', strtolower($data['email']))->exists()) {
            return back()->with('error', __('tch.inviteEmailTaken'))->withInput();
        }

        // Build the structured assignments payload — only keep entries for
        // classes that actually belong to this school. Each row stores its
        // class_id, the chosen subjects, and the is_primary flag.
        $validClassIds = SchoolClass::where('school_id', $me->school_id)
            ->whereIn('id', array_keys($data['assignments'] ?? []))
            ->pluck('id')->all();

        $structured = [];
        foreach ($validClassIds as $classId) {
            $row = $data['assignments'][$classId] ?? [];
            $subjects = collect($row['subjects'] ?? [])
                ->map(fn ($s) => trim($s))
                ->filter(fn ($s) => $s !== '')
                ->unique(fn ($s) => mb_strtolower($s))
                ->values()->all();
            $structured[] = [
                'class_id' => $classId,
                'subjects' => $subjects,
                'is_primary' => ! empty($row['is_primary']),
            ];
        }

        // 48 random chars (~285 bits) from Str::random's CSPRNG. Only
        // the hash is persisted; the plaintext lives in the URL below and
        // nowhere else, so the invites table is not a credential store.
        $token = Str::random(48);
        Invite::create([
            'id' => Invite::tokenHash($token),
            'school_id' => $me->school_id,
            'email' => strtolower($data['email']),
            'name' => $data['name'],
            'role' => $data['role'] ?? 'teacher',
            'invited_by' => $me->id,
            'expires_at' => now()->addHours((int) config('auth.invite_expiry_hours')),
            'assigned_classes' => json_encode($structured),
        ]);

        $url = url('/join/'.$token);

        return back()
            ->with('toast', __('tch.inviteCreated'))
            ->with('inviteUrl', $url);
    }

    /**
     * Soft-revoke a teacher: stamp deactivated_at, kill all sessions, and
     * clear class assignments. The user row stays around so attendance and
     * grade history they recorded keeps a valid foreign key.
     *
     * Guards:
     *   - principal-only (route-level + recheck)
     *   - target must belong to this school
     *   - can't revoke yourself (would lock you out)
     *   - can't revoke the last active principal of the school
     */
    public function revokeTeacher(Request $request, string $teacher)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $target = User::where('id', $teacher)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        if ($target->id === $me->id) {
            return back()->with('error', __('tch.revoke.cantSelf'));
        }
        if ($target->role === 'principal') {
            $otherActivePrincipals = User::where('school_id', $me->school_id)
                ->where('role', 'principal')
                ->whereNull('deactivated_at')
                ->where('id', '!=', $target->id)
                ->count();
            if ($otherActivePrincipals === 0) {
                return back()->with('error', __('tch.revoke.lastPrincipal'));
            }
        }

        DB::transaction(function () use ($target, $me) {
            User::where('id', $target->id)->update([
                'deactivated_at' => now(),
                'deactivated_by' => $me->id,
            ]);
            DB::table('teacher_classes')->where('teacher_id', $target->id)->delete();
            SessionRow::where('user_id', $target->id)->delete();
        });

        return back()->with('toast', __('tch.revoke.done', ['name' => $target->name]));
    }

    public function restoreTeacher(Request $request, string $teacher)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $target = User::where('id', $teacher)
            ->where('school_id', $me->school_id)
            ->whereNotNull('deactivated_at')
            ->firstOrFail();

        User::where('id', $target->id)->update([
            'deactivated_at' => null,
            'deactivated_by' => null,
        ]);

        return back()->with('toast', __('tch.restore.done', ['name' => $target->name]));
    }

    /**
     * Promote a teacher to principal, or demote a principal to teacher.
     * Demotion is blocked for the last active principal so the school is
     * never left without one.
     */
    public function updateTeacherRole(Request $request, string $teacher)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        $data = $request->validate([
            'role' => 'required|in:teacher,principal',
        ]);

        $target = User::where('id', $teacher)
            ->where('school_id', $me->school_id)
            ->firstOrFail();

        if ($target->id === $me->id && $data['role'] !== 'principal') {
            return back()->with('error', __('tch.role.cantDemoteSelf'));
        }
        if ($target->role === 'principal' && $data['role'] !== 'principal') {
            $otherActivePrincipals = User::where('school_id', $me->school_id)
                ->where('role', 'principal')
                ->whereNull('deactivated_at')
                ->where('id', '!=', $target->id)
                ->count();
            if ($otherActivePrincipals === 0) {
                return back()->with('error', __('tch.role.lastPrincipal'));
            }
        }

        User::where('id', $target->id)->update(['role' => $data['role']]);

        return back()->with('toast', __('tch.role.done', ['name' => $target->name]));
    }

    public function cancelInvite(Request $request, string $token)
    {
        $me = $request->attributes->get('me');
        if (! $me->isPrincipal()) {
            abort(403);
        }

        // Scope to the school so a principal of school A can't revoke
        // school B's invite even if they guess the token. Soft-cancel via
        // a `cancelled_at` timestamp + audit fields so we keep the trail.
        $invite = Invite::where('id', $token)
            ->where('school_id', $me->school_id)
            ->whereNull('accepted_at')
            ->whereNull('cancelled_at')
            ->first();

        if (! $invite) {
            return back()->with('error', __('tch.invite.notFound'));
        }

        $invite->update([
            'cancelled_at' => now(),
            'cancelled_by' => $me->id,
        ]);

        return back()->with('toast', __('tch.invite.cancelled', ['name' => $invite->name]));
    }
}

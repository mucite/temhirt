<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\Grade;
use App\Models\Invite;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use App\Services\BillingGate;
use App\Services\SmsService;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Dashboard controller — thin. All it does is read the current user's
 * scope (auth + class are injected by `AuthSchoolMiddleware`), gather
 * a small bag of metrics, and render. Heavy logic (if any grew) would
 * move to App\Actions\*.
 */
class DashboardController extends Controller
{
    public function show(Request $request): View
    {
        /** @var User $me */
        $me = $request->attributes->get('me');
        /** @var ?SchoolClass $activeClass */
        $activeClass = $request->attributes->get('activeClass');

        if (! $activeClass) {
            return view('dashboard', [
                'me' => $me,
                'activeClass' => null,
                'metrics' => null,
                'announcements' => collect(),
                'checklist' => $this->buildChecklist($me),
            ]);
        }

        // Day and month boundaries are the school's, in Addis; the
        // timestamp bounds go back to UTC because created_at is UTC.
        $localNow = now('Africa/Addis_Ababa');
        $today = $localNow->toDateString();
        $sevenDaysAgo = $localNow->copy()->subDays(7)->toDateString();
        $startOfMonth = $localNow->copy()->startOfMonth()->utc();
        $startOfDay = $localNow->copy()->startOfDay()->utc();

        // ── Students: total + tuition-overdue count in one row ────
        // Two count() calls collapsed into one CASE-aggregate query.
        $studentRow = Student::where('class_id', $activeClass->id)
            ->where('is_active', true)
            ->selectRaw('
                count(*)                                                as total,
                sum(case when tuition_overdue = 1 then 1 else 0 end)    as tuition_overdue
            ')
            ->first();

        // ── Attendance: present, absent, AND 7-day rate, all at once ──
        // Pulls per-day rows for class within last 7 days; aggregates today's
        // present/absent and the 7-day average percent in PHP — one query
        // instead of three.
        $attRows = Attendance::where('class_id', $activeClass->id)
            ->where('date', '>=', $sevenDaysAgo)
            ->selectRaw('date, status, count(*) as c')
            ->groupBy('date', 'status')
            ->get();

        $presentToday = 0;
        $absentToday = 0;
        $totalAtt = 0;
        $presentAtt = 0;
        foreach ($attRows as $r) {
            $totalAtt += (int) $r->c;
            if ($r->status === 'present') {
                $presentAtt += (int) $r->c;
            }
            if ($r->date === $today) {
                if ($r->status === 'present') {
                    $presentToday = (int) $r->c;
                }
                if ($r->status === 'absent') {
                    $absentToday = (int) $r->c;
                }
            }
        }
        $attendanceRate7d = $totalAtt > 0 ? (int) round(($presentAtt / $totalAtt) * 100) : 0;

        $metrics = [
            'totalStudents' => (int) ($studentRow->total ?? 0),
            'presentToday' => $presentToday,
            'absentToday' => $absentToday,
            'tuitionOverdue' => (int) ($studentRow->tuition_overdue ?? 0),
            'attendanceRate7d' => $attendanceRate7d,

            'smsSentToday' => SmsMessage::where('school_id', $me->school_id)
                ->where('created_at', '>=', $startOfDay)
                ->whereIn('status', ['sent', 'delivered'])
                ->count(),

            'announcementsMonth' => Announcement::where('school_id', $me->school_id)
                ->where('created_at', '>=', $startOfMonth)
                ->count(),
        ];

        $announcements = Announcement::where('school_id', $me->school_id)
            ->where(function ($q) use ($activeClass) {
                $q->where('class_id', $activeClass->id)->orWhereNull('class_id');
            })
            ->orderByDesc('created_at')
            ->limit(3)
            ->get();

        // Platform-side SMS readout (principals only). Counts ACROSS the
        // platform (every school) — this is the founder's view of what
        // the gateway bill is going to look like, plus headroom against
        // the current tier's daily cap. Hidden for teachers.
        $smsUsage = $me->isPrincipal() ? $this->smsUsageReadout() : null;

        // Billing-lifecycle banner. Visible to everyone (parents getting
        // SMS depends on it), surfaced as info/warning/danger based on
        // current state. Computed once here so the view stays clean.
        $billing = $me->isPrincipal()
            ? BillingGate::status($me->school_id)
            : null;

        // Queued-SMS count. When deliverDue can't claim a school's batch
        // because their daily/monthly bucket is empty, those rows stay
        // status='scheduled' and roll over via the 21:01 cron until the
        // cap resets (next month) OR the principal buys a top-up. The
        // queue is invisible from the principal's seat unless we surface
        // it — without this signal, "I bought a top-up but nothing changed"
        // is the failure mode. Hidden when 0.
        $queuedSmsCount = $me->isPrincipal()
            ? SmsMessage::where('school_id', $me->school_id)
                ->where('status', 'scheduled')
                ->count()
            : 0;

        // Whether today counts as a class day for this school. Drives the
        // "X students absent today" banner — on weekends and holidays the
        // banner is meaningless and confusing (it would say "10 absent"
        // when really nobody was supposed to be at school anyway).
        $isClassDay = $me->school->isClassDay(now());

        $checklist = $this->buildChecklist($me);

        // Compose authorization mirrors AnnouncementsController: principals
        // OR a teacher who is the homeroom (is_primary=1) on at least one
        // class. Subject-only teachers (is_primary=0) are NOT allowed to
        // compose announcements; the dashboard quick-action card must hide
        // for them so a click doesn't land on the gated compose page.
        $canCompose = $me->isPrincipal()
            || $me->classes()->wherePivot('is_primary', true)->exists();

        return view('dashboard', compact('me', 'activeClass', 'metrics', 'announcements', 'smsUsage', 'billing', 'isClassDay', 'checklist', 'queuedSmsCount', 'canCompose'));
    }

    /**
     * First-run setup checklist. Two flavours:
     *   - principal: real one-off setup (KYC, classes, billing, …) —
     *     imperative tone, "do this to start the school".
     *   - teacher: feature orientation (attendance, announcements, grades,
     *     parent notes) — soft tone, items auto-tick the first time the
     *     teacher uses each feature naturally. The goal is "grasp what's
     *     here", not "force them to try".
     *
     * Returns an empty array when the role has nothing to onboard, when
     * every item is satisfied, or (for teachers) when no class is yet
     * assigned to them. The view then renders nothing.
     */
    private function buildChecklist(User $me): array
    {
        if ($me->isPrincipal()) {
            $flavor = 'principal';
            $items = $this->principalChecklist($me);
        } elseif ($me->role === 'teacher' && $me->classes()->exists()) {
            $flavor = 'teacher';
            $items = $this->teacherChecklist($me);
        } else {
            return [];
        }

        $allDone = ! collect($items)->contains(fn ($i) => ! $i['done']);

        return $allDone ? [] : ['flavor' => $flavor, 'items' => $items];
    }

    /**
     * Principal items. Tenant-scoped queries (SchoolClass, Student, Invite,
     * Subscription) flow through BelongsToSchool. User is filtered manually
     * because that model is not tenant-scoped.
     */
    private function principalChecklist(User $me): array
    {
        // KYC tri-state. Default "todo" copy is written for the never-yet-
        // submitted case (which only happens defensively — signup always
        // writes 'pending'). Pending and rejected each get tailored copy
        // so the principal sees what's actually happening on this row
        // instead of "Add your school details" while the data is already
        // in. 'pending' is non-actionable on their side (waiting on us),
        // so the view renders it as an "Under review" status, not a CTA.
        $kycStatus = $me->school instanceof School ? $me->school->kyc_status : null;
        $kycItem = ['key' => 'kyc', 'route' => 'settings.school'];
        if ($kycStatus === 'verified') {
            $kycItem += [
                'title' => __('dash.checklist.kyc'),
                'desc' => __('dash.checklist.kycDesc'),
                'state' => 'done',
                'done' => true,
            ];
        } elseif ($kycStatus === 'rejected') {
            $kycItem += [
                'title' => __('dash.checklist.kycRejected'),
                'desc' => __('dash.checklist.kycRejectedDesc'),
                'state' => 'todo',
                'done' => false,
                'cta' => __('dash.checklist.kycRejectedCta'),
            ];
        } elseif ($kycStatus === 'pending') {
            $kycItem += [
                'title' => __('dash.checklist.kycPending'),
                'desc' => __('dash.checklist.kycPendingDesc'),
                'state' => 'pending',
                'done' => false,
            ];
        } else {
            // No school row yet — shouldn't reach this, but defensive.
            $kycItem += [
                'title' => __('dash.checklist.kyc'),
                'desc' => __('dash.checklist.kycDesc'),
                'state' => 'todo',
                'done' => false,
            ];
        }

        return [
            [
                'key' => 'phone',
                'title' => __('dash.checklist.verifyPhone'),
                'desc' => __('dash.checklist.verifyPhoneDesc'),
                'route' => 'verify.phone',
                'done' => $me->isPhoneVerified(),
            ],
            $kycItem,
            [
                'key' => 'class',
                'title' => __('dash.checklist.firstClass'),
                'desc' => __('dash.checklist.firstClassDesc'),
                'route' => 'settings.classes',
                'done' => SchoolClass::query()->exists(),
            ],
            [
                'key' => 'students',
                'title' => __('dash.checklist.importStudents'),
                'desc' => __('dash.checklist.importStudentsDesc'),
                'route' => 'students.import',
                'done' => Student::query()->exists(),
            ],
            [
                'key' => 'teacher',
                'title' => __('dash.checklist.inviteTeacher'),
                'desc' => __('dash.checklist.inviteTeacherDesc'),
                'route' => 'settings.teachers',
                'done' => User::where('school_id', $me->school_id)
                    ->where('role', 'teacher')
                    ->exists()
                    || Invite::where('role', 'teacher')
                        ->whereNull('cancelled_at')
                        ->exists(),
            ],
            [
                'key' => 'billing',
                'title' => __('dash.checklist.billing'),
                'desc' => __('dash.checklist.billingDesc'),
                'route' => 'settings.billing',
                'done' => Subscription::whereNotNull('paid_at')->exists(),
            ],
        ];
    }

    /**
     * Teacher items — feature orientation, not a to-do list. Each item
     * describes what a feature does and links to it; ticks off the first
     * time the teacher uses that feature naturally.
     *
     * Phone verification is intentionally omitted — nothing in the teacher
     * flow depends on it (sign-in, attendance, announcements, even
     * password-reset SMS all work on an unverified number). Asking
     * teachers to verify is friction with no payoff.
     *
     * Gated upstream on the teacher having ≥1 assigned class — otherwise
     * none of these features are reachable for them anyway.
     */
    private function teacherChecklist(User $me): array
    {
        // Homeroom (primary) gate. Daily attendance and class announcements
        // are write-restricted to the class's primary teacher in their
        // respective controllers (AttendanceController, AnnouncementsController),
        // so showing those items to a subject-only teacher would be a
        // dead-end CTA — they'd land on a read-only page with nothing to do.
        $isHomeroomAnywhere = $me->classes()
            ->wherePivot('is_primary', true)
            ->exists();

        $items = [];

        if ($isHomeroomAnywhere) {
            $items[] = [
                'key' => 'attendance',
                'title' => __('dash.checklist.dailyAttendance'),
                'desc' => __('dash.checklist.dailyAttendanceDesc'),
                'route' => 'attendance',
                'done' => Attendance::where('marked_by', $me->id)->exists(),
            ];
            $items[] = [
                'key' => 'announcement',
                'title' => __('dash.checklist.classAnnouncements'),
                'desc' => __('dash.checklist.classAnnouncementsDesc'),
                'route' => 'announcements.create',
                'done' => Announcement::where('created_by', $me->id)->exists(),
            ];
        }

        // Grades and per-parent notes are open to any teacher with a class
        // assignment (subject teachers included).
        $items[] = [
            'key' => 'grades',
            'title' => __('dash.checklist.gradeRecords'),
            'desc' => __('dash.checklist.gradeRecordsDesc'),
            'route' => 'grades',
            'done' => Grade::where('recorded_by', $me->id)->exists(),
        ];
        // Note: filter on `type='note'`, not the template id. SmsMessage
        // stores Templates::meta()[type], and the parent-note template is
        // the only one carrying type='note', so this is precise. Counts
        // attempts (status=skipped is included) — the goal is "have they
        // discovered the feature", not "did the gateway succeed".
        $items[] = [
            'key' => 'parentNote',
            'title' => __('dash.checklist.parentNote'),
            'desc' => __('dash.checklist.parentNoteDesc'),
            'route' => 'students',
            'done' => SmsMessage::where('sent_by', $me->id)
                ->where('type', 'note')
                ->exists(),
        ];

        return $items;
    }

    /**
     * Tiny helper: today + month-to-date sent counts across ALL schools,
     * priced at the gateway tier configured in services.sms. Returns
     * null fields when there's nothing to report so the view can hide the
     * card cleanly on a fresh install.
     *
     * Counts only outbound SMS that actually left the gateway (status in
     * sent/delivered) — pending and failed don't bill.
     */
    private function smsUsageReadout(): array
    {
        $startOfDay = now('Africa/Addis_Ababa')->startOfDay()->utc();
        $startOfMonth = now('Africa/Addis_Ababa')->startOfMonth()->utc();

        // We DO NOT want this readout to be tenant-scoped — it's the
        // platform-wide bill view. Run outside TenantContext.
        return TenantContext::runWithout(function () use ($startOfDay, $startOfMonth) {
            // Today + month-to-date in one aggregate (today rows are a
            // subset of MTD rows, so we scan once and split with a CASE).
            // Replaces two separate count() round-trips.
            $row = DB::table('sms_messages')
                ->where('created_at', '>=', $startOfMonth)
                ->whereIn('status', ['sent', 'delivered'])
                ->selectRaw(
                    'COUNT(*) AS mtd, '.
                    'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS today, '.
                    'SUM(segments) AS mtd_segments, '.
                    'SUM(CASE WHEN created_at >= ? THEN segments ELSE 0 END) AS today_segments',
                    [$startOfDay, $startOfDay]
                )
                ->first();
            // Message counts drive the volume display (a principal counts
            // messages); segment sums drive the money (the SMS gateway bills
            // segments).
            $today = (int) ($row->today ?? 0);
            $mtd = (int) ($row->mtd ?? 0);
            $todaySegments = (int) ($row->today_segments ?? 0);
            $mtdSegments = (int) ($row->mtd_segments ?? 0);

            $vat = 1 + ((float) config('services.sms.vat_pct', 15) / 100);
            $cap = (int) config('services.sms.daily_cap', 1000);
            $tier = (string) config('services.sms.tier', 'small');
            $plan = (float) config('services.sms.plan_fee_etb', 1999);

            // Days elapsed in the month (use 1 minimum so day-1 doesn't divide-by-zero).
            $daysIn = max(1, (int) now()->day);
            $projectedMonth = (int) round(($mtd / $daysIn) * (int) now()->daysInMonth);
            $projectedSegments = (int) round(($mtdSegments / $daysIn) * (int) now()->daysInMonth);

            return [
                'tier' => $tier,
                'today' => $today,
                'mtd' => $mtd,
                'projectedMonth' => $projectedMonth,
                'cap' => $cap,
                'capPct' => $cap > 0 ? min(100, (int) round(($today / $cap) * 100)) : 0,
                // Priced off the summed segment counts stored on each
                // row — exact, where multiplying messages by an average
                // would be an estimate.
                'todayCostEtb' => SmsService::costEtbForSegments($todaySegments),
                'mtdCostEtb' => SmsService::costEtbForSegments($mtdSegments),
                'projMonthCostEtb' => SmsService::costEtbForSegments($projectedSegments),
                'planFeeEtb' => round($plan * $vat, 2),
            ];
        });
    }

    /**
     * Self-send a test SMS to the logged-in user's own phone. Used as
     * the live demo during sales calls — principal sees the SMS land
     * on their own device, no fake students needed.
     *
     * Counts toward the school's monthly SMS bucket like any other send;
     * the route-level throttle prevents button-spam blowing the bucket.
     * Restricted to the user's own phone (phones table is not exposed
     * to free-text input here).
     */
    public function sendTestSms(Request $request, SmsService $sms)
    {
        $me = $request->attributes->get('me');

        if (! $me->phone) {
            return back()->with('error', __('dash.testSms.noPhone'));
        }

        $r = $sms->send(
            $me->school_id,
            $me->name,
            $me->phone,
            'dashboard_test',
            ['schoolName' => $me->school->name],
            app()->getLocale() === 'am' ? 'am' : 'en',
            null,
            $me->id,
        );

        return back()->with(
            $r['ok'] ? 'toast' : 'error',
            $r['ok']
                ? __('dash.testSms.sent', ['phone' => $me->phone])
                : ($r['error'] ?? __('dash.testSms.failed'))
        );
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminCreateSchoolRequest;
use App\Models\AdminAction;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use App\Services\BillingGate;
use App\Services\SmsService;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Platform super-admin: KYC review of schools, plus a thin operational
 * dashboard. AuthSchool's super-admin path has already disabled tenant
 * scoping for this user — every query here runs across the whole platform.
 *
 * Action flow:
 *   list-pending → review one school → call principal → verify (or reject
 *   with reason). Verify fires an SMS so the principal knows checkout is
 *   unlocked without us having to email them.
 */
class SchoolsController extends Controller
{
    public function index(Request $request)
    {
        $status = in_array($request->query('status'), ['pending', 'verified', 'rejected'], true)
            ? $request->query('status') : null;
        $attention = $request->query('view') === 'attention';

        $sort = in_array($request->query('sort'), ['recent', 'oldest', 'name', 'urgent'], true)
            ? $request->query('sort') : 'urgent';

        $q = trim((string) $request->query('q', ''));

        $graceCutoff = now()->subDays(BillingGate::GRACE_DAYS);

        $base = School::query()
            ->where('id', '!=', 'platform-admin')   // hide internal
            ->when($status, fn ($s) => $s->where('kyc_status', $status))
            ->when($attention, function ($s) use ($graceCutoff) {
                $s->where('plan', '!=', 'trial')
                    ->where('current_period_end', '<', $graceCutoff);
            })
            ->when($q !== '', function ($s) use ($q) {
                $like = '%'.$q.'%';
                $s->where(fn ($w) => $w->where('name', 'like', $like)
                    ->orWhere('license_number', 'like', $like)
                    ->orWhere('region', 'like', $like)
                    ->orWhere('city', 'like', $like));
            });

        // Sort options. Default 'urgent' = pending KYC + past-grace bubble
        // to the top so the founder sees what to act on first.
        match ($sort) {
            'recent' => $base->orderByDesc('created_at'),
            'oldest' => $base->orderBy('created_at'),
            'name' => $base->orderBy('name'),
            // CASE WHEN, not FIELD(): FIELD is MySQL-only and this is the
            // DEFAULT sort, so under SQLite the admin schools list threw
            // "no such function: FIELD" on its own landing page — which is
            // also why nothing in tests/ could cover it.
            default => $base
                ->orderByRaw(
                    "CASE kyc_status WHEN 'pending' THEN 1 WHEN 'rejected' THEN 2 ".
                    "WHEN 'verified' THEN 3 ELSE 4 END"
                )
                ->orderBy('created_at'),
        };

        $schools = $base->paginate(15)->withQueryString();

        // Decorate each row in one batch — student counts + principal phone
        // + this-month SMS usage. Avoids N+1 across the page.
        $schoolIds = $schools->pluck('id');
        $studentCounts = Student::whereIn('school_id', $schoolIds)
            ->where('is_active', true)
            ->selectRaw('school_id, count(*) as c')
            ->groupBy('school_id')
            ->pluck('c', 'school_id');
        $principalPhones = User::whereIn('school_id', $schoolIds)
            ->whereIn('role', ['principal', 'admin'])
            ->whereNull('deactivated_at')
            ->select('school_id', 'name', 'phone', 'email')
            ->orderBy('created_at')
            ->get()
            ->keyBy('school_id');

        // Monthly SMS usage per school — same window as BillingGate uses
        // (calendar month in Africa/Addis_Ababa). Cheap aggregate.
        $monthStart = now()->setTimezone('Africa/Addis_Ababa')->startOfMonth();
        // SUM(segments), not count(*) — this figure is compared against
        // BillingGate::MONTHLY_SEGMENT_CAP, which budgets segments. A row
        // count here would render a school at 60% of its cap as 30%.
        $monthlyUsed = SmsMessage::whereIn('school_id', $schoolIds)
            ->whereIn('status', ['sent', 'delivered'])
            ->where('created_at', '>=', $monthStart)
            ->selectRaw('school_id, sum(segments) as c')
            ->groupBy('school_id')
            ->pluck('c', 'school_id');

        $schools->getCollection()->each(function ($s) use ($studentCounts, $principalPhones, $monthlyUsed) {
            $s->student_count = (int) ($studentCounts[$s->id] ?? 0);
            $p = $principalPhones[$s->id] ?? null;
            $s->principal_name = $p->name ?? null;
            $s->principal_phone = $p->phone ?? null;
            $s->principal_email = $p->email ?? null;

            // Per-school SMS usage decoration. Only meaningful for paid
            // schools (trial uses a different gate). Trial rows get null
            // and the view skips the badge.
            // The cap is a positive constant, so no divide-by-zero guard
            // is needed here — the old `$cap > 0 ? … : 0` ternary was dead
            // in both directions.
            $cap = BillingGate::MONTHLY_SEGMENT_CAP;
            $s->monthly_sms_used = $s->plan === 'trial' ? null : (int) ($monthlyUsed[$s->id] ?? 0);
            $s->monthly_sms_pct = $s->plan === 'trial' ? null
                : (int) round((($monthlyUsed[$s->id] ?? 0) / $cap) * 100);

            // Lifecycle state — same shape as BillingGate::status() returns
            // but cheap (no extra query, just compute from columns we have).
            $s->lifecycle = self::computeLifecycle($s);
        });

        $counts = School::query()
            ->where('id', '!=', 'platform-admin')
            ->when($q !== '', function ($s) use ($q) {
                $like = '%'.$q.'%';
                $s->where(fn ($w) => $w->where('name', 'like', $like)
                    ->orWhere('license_number', 'like', $like)
                    ->orWhere('region', 'like', $like)
                    ->orWhere('city', 'like', $like));
            })
            ->selectRaw('kyc_status, count(*) as c')
            ->groupBy('kyc_status')
            ->pluck('c', 'kyc_status')->all();

        $attentionCount = School::query()
            ->where('id', '!=', 'platform-admin')
            ->where('plan', '!=', 'trial')
            ->where('current_period_end', '<', $graceCutoff)
            ->when($q !== '', function ($s) use ($q) {
                $like = '%'.$q.'%';
                $s->where(fn ($w) => $w->where('name', 'like', $like)
                    ->orWhere('license_number', 'like', $like)
                    ->orWhere('region', 'like', $like)
                    ->orWhere('city', 'like', $like));
            })
            ->count();

        // Platform-default sender currently in effect — what every school
        // with a NULL sms_sender column will send as. Surfaced on the
        // page so the admin can see what they're about to change before
        // submitting the platform-default form.
        $platformDefaultSender = School::platformDefaultSender();
        $platformAdminRow = School::find('platform-admin');
        $platformDefaultIsCustom = $platformAdminRow && $platformAdminRow->effectiveSmsSender() !== null;

        return view('admin.schools.index', [
            'schools' => $schools,
            'status' => $status,
            'attention' => $attention,
            'attentionCount' => $attentionCount,
            'sort' => $sort,
            'q' => $q,
            'counts' => array_merge(
                ['pending' => 0, 'verified' => 0, 'rejected' => 0],
                array_map('intval', $counts)
            ),
            'platformDefaultSender' => $platformDefaultSender,
            'platformDefaultIsCustom' => $platformDefaultIsCustom,
        ]);
    }

    /**
     * Derive a lifecycle label + days-from-now from the school's plan +
     * date columns. Cheap because the row is already in memory; no DB hit.
     *
     * @return array{label:string, days:int, urgent:bool}
     */
    private static function computeLifecycle(School $s): array
    {
        $now = now();
        if ($s->plan === 'trial') {
            $end = $s->trial_ends_at;
            if (! $end) {
                return ['label' => 'trial', 'days' => 0, 'urgent' => false];
            }
            $days = (int) ceil($now->diffInSeconds($end, false) / 86400);

            return [
                'label' => $end->isPast() ? 'trial_expired' : 'trial',
                'days' => max(0, $days),
                'urgent' => $end->isPast(),
            ];
        }

        $end = $s->current_period_end;
        if (! $end) {
            return ['label' => 'paid_expired', 'days' => 0, 'urgent' => true];
        }

        $days = (int) ceil($now->diffInSeconds($end, false) / 86400);
        $graceEnd = $end->copy()->addDays(BillingGate::GRACE_DAYS);

        if ($end->isFuture()) {
            return ['label' => 'paid', 'days' => max(0, $days), 'urgent' => false];
        }
        if ($graceEnd->isFuture()) {
            return ['label' => 'paid_grace', 'days' => 0, 'urgent' => true];
        }

        return ['label' => 'paid_expired', 'days' => 0, 'urgent' => true];
    }

    public function show(Request $request, string $school)
    {
        $row = School::findOrFail($school);

        // Quick context: principal, student count, recent subs, recent SMS.
        $principal = User::where('school_id', $row->id)
            ->whereIn('role', ['principal', 'admin'])
            ->whereNull('deactivated_at')
            ->orderBy('created_at')
            ->first();

        $studentCount = Student::where('school_id', $row->id)->where('is_active', true)->count();

        $subs = Subscription::where('school_id', $row->id)
            ->orderByDesc('created_at')->limit(5)->get();

        $smsTotals = SmsMessage::where('school_id', $row->id)
            ->selectRaw('count(*) as total,
                         sum(case when status in (\'sent\',\'delivered\') then 1 else 0 end) as ok,
                         sum(case when status = \'failed\' then 1 else 0 end) as failed')
            ->first();

        // Recent admin actions on this school. Includes comps, extensions,
        // suspensions — distinct from the kyc_notes audit which only covers
        // verify/reject decisions.
        $adminActions = AdminAction::where('school_id', $row->id)
            ->with('admin:id,name')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        return view('admin.schools.show', [
            'school' => $row,
            'principal' => $principal,
            'studentCount' => $studentCount,
            'subs' => $subs,
            'smsTotals' => $smsTotals,
            'adminActions' => $adminActions,
        ]);
    }

    /**
     * Live debug panel for one school. Single-page diagnostic view that
     * surfaces every signal needed to answer "what's happening with this
     * school right now" without pulling the production database to a
     * developer machine. Auto-refreshes every 10s in the browser.
     *
     * Sections:
     *   - Live billing-gate state (resolves "why is their SMS blocked?")
     *   - Last 30 SMS with status + raw error_message (translated in view)
     *   - Queue snapshot: scheduled (rolled-over), pending Chapa subs
     *   - Recent sessions: who logged in, from where, when
     *   - Last 20 admin actions (audit trail in context)
     *   - Recent failed jobs whose payload mentions this school
     *
     * Super-admin only — surfaces session IDs, payment refs, gateway
     * error strings, and gives a god-eye view across one school's data.
     * Sales doesn't need this and shouldn't see session-level data.
     *
     * Cost per request: ~7 indexed lookups against (school_id, ...)
     * composites — equivalent to a dashboard load. Safe to refresh
     * every 10s on shared hosting.
     */
    public function debug(string $school)
    {
        $row = School::findOrFail($school);

        // Billing-gate state — the most-asked question when a principal
        // calls in ("my SMS isn't sending"). Same call the BillingGate
        // banner makes; consistent answer.
        $billing = BillingGate::status($row->id);

        // Last 30 SMS for this school across every type. We pull more
        // columns than the principal-side log so the operator can spot
        // patterns: same recipient retried 5×, same gateway error code
        // across an hour, an entire batch failing on auth.
        $recentSms = TenantContext::runWithout(fn () => SmsMessage::query()
            ->where('school_id', $row->id)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get(['id', 'recipient_phone', 'recipient_name', 'type', 'status',
                'error_message', 'provider_error', 'scheduled_for', 'created_at', 'sent_at']));

        // Queue snapshot — counts only, no row scan. "Are they stuck?"
        // answered by comparing scheduled (rolled-over future) vs the
        // small number of recent failures.
        $queue = TenantContext::runWithout(fn () => [
            'scheduled' => (int) SmsMessage::where('school_id', $row->id)
                ->where('status', 'scheduled')->count(),
            'failedLast24h' => (int) SmsMessage::where('school_id', $row->id)
                ->where('status', 'failed')
                ->where('created_at', '>=', now()->subDay())
                ->count(),
            'pendingSubs' => (int) Subscription::where('school_id', $row->id)
                ->where('status', 'pending')->count(),
        ]);

        // Recent sessions for this school's users. The school's user IDs
        // are pulled once, then sessions filtered by IN — keeps the
        // sessions scan tight even on a large platform-wide table.
        $userIds = User::where('school_id', $row->id)->pluck('id')->all();
        $recentSessions = $userIds
            ? SessionRow::whereIn('user_id', $userIds)
                ->with('user:id,name,role,phone')
                ->orderByDesc('last_activity_at')
                ->limit(10)
                ->get(['id', 'user_id', 'last_activity_at', 'expires_at', 'chapa_checkout_until'])
            : collect();

        // Last 20 admin actions — superset of what the show page renders
        // (10), because the debug panel is for incident timelines where
        // a few extra rows of context matter.
        $adminActions = AdminAction::where('school_id', $row->id)
            ->with('admin:id,name')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        // Pending Chapa transactions: did the principal start a checkout
        // and never come back? Stuck-pending is the #1 "I paid but it's
        // not showing" support ticket.
        $pendingSubs = Subscription::where('school_id', $row->id)
            ->where('status', 'pending')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        // Failed jobs whose payload mentions this school's id. Cheap on
        // a small failed_jobs table; bound to last 50 to keep it cheap
        // forever. payload is a serialized blob — string-match on the
        // school id is enough for the timeline; click-through goes to
        // /admin/queue for the full payload.
        $failedJobs = DB::table('failed_jobs')
            ->where('payload', 'like', '%'.$row->id.'%')
            ->orderByDesc('failed_at')
            ->limit(10)
            ->get(['id', 'queue', 'exception', 'failed_at']);

        return view('admin.schools.debug', [
            'school' => $row,
            'billing' => $billing,
            'recentSms' => $recentSms,
            'queue' => $queue,
            'recentSessions' => $recentSessions,
            'adminActions' => $adminActions,
            'pendingSubs' => $pendingSubs,
            'failedJobs' => $failedJobs,
        ]);
    }

    public function verify(Request $request, string $school, SmsService $sms)
    {
        $me = $request->attributes->get('me');
        $row = School::findOrFail($school);

        $data = $request->validate([
            'note' => 'nullable|string|max:500',
        ]);

        $row->update([
            'kyc_status' => 'verified',
            'kyc_verified_at' => now(),
            'kyc_verified_by' => $me->id,
            'kyc_notes' => self::appendNote($row->kyc_notes, $me, 'verified', $data['note'] ?? null),
        ]);

        // Notify the principal so they know to subscribe — phone is the
        // verified channel, so SMS is the right surface (we just confirmed
        // it during onboarding OTP). Tolerate quiet-hour failure: a 1-day
        // delay is acceptable and the dashboard banner clears immediately
        // either way.
        $principal = User::where('school_id', $row->id)
            ->whereIn('role', ['principal', 'admin'])
            ->whereNull('deactivated_at')
            ->orderBy('created_at')
            ->first();
        if ($principal && ($principal->phone || $row->phone)) {
            TenantContext::runWithout(function () use ($sms, $row, $principal) {
                $sms->send(
                    $row->id,
                    $principal->name,
                    $principal->phone ?? $row->phone,
                    'school_verified_notice',
                    [
                        'name' => explode(' ', $principal->name)[0] ?? $principal->name,
                        'schoolName' => $row->name,
                    ],
                    'am',
                    $row->id,
                    $principal->id,
                );
            });
        }

        return back()->with('toast', __('admin.schools.toast.verified', ['name' => $row->name]));
    }

    public function reject(Request $request, string $school, SmsService $sms)
    {
        $me = $request->attributes->get('me');
        $row = School::findOrFail($school);

        $data = $request->validate([
            'note' => 'required|string|min:5|max:500',
        ]);

        $row->update([
            'kyc_status' => 'rejected',
            'kyc_verified_at' => null,
            'kyc_verified_by' => $me->id,
            'kyc_notes' => self::appendNote($row->kyc_notes, $me, 'rejected', $data['note']),
        ]);

        // SMS the principal with a short reason so they can fix and re-apply.
        $principal = User::where('school_id', $row->id)
            ->whereIn('role', ['principal', 'admin'])
            ->whereNull('deactivated_at')
            ->orderBy('created_at')
            ->first();
        if ($principal && ($principal->phone || $row->phone)) {
            TenantContext::runWithout(function () use ($sms, $row, $principal, $data) {
                $sms->send(
                    $row->id,
                    $principal->name,
                    $principal->phone ?? $row->phone,
                    'school_rejected_notice',
                    [
                        'name' => explode(' ', $principal->name)[0] ?? $principal->name,
                        'schoolName' => $row->name,
                        'reason' => mb_substr($data['note'], 0, 80),
                    ],
                    'am',
                    $row->id,
                    $principal->id,
                );
            });
        }

        return back()->with('toast', __('admin.schools.toast.rejected', ['name' => $row->name]));
    }

    /**
     * White-glove onboarding form. The super-admin met the principal in
     * person / over a call and is creating the school directly so the
     * principal doesn't have to fight a public signup form. Auto-verifies
     * (we already trust this school by virtue of the in-person meeting).
     */
    public function create(Request $request)
    {
        return view('admin.schools.create');
    }

    public function store(AdminCreateSchoolRequest $request)
    {
        $data = $request->validated();
        $me = $request->attributes->get('me');
        $schoolId = (string) Str::uuid();

        DB::transaction(function () use ($data, $schoolId, $me) {
            School::create([
                'id' => $schoolId,
                'name' => $data['school_name'],
                'phone' => $data['school_phone'],
                'license_number' => $data['license_number'],
                'region' => $data['region'],
                'city' => $data['city'],
                'address' => $data['address'] ?? null,
                // Auto-verified: super-admin vouched for them by hand.
                'kyc_status' => 'verified',
                'kyc_verified_at' => now(),
                'kyc_verified_by' => $me->id,
                'kyc_notes' => '['.now()->format('Y-m-d H:i').'] created + verified by '
                                     .$me->name.' (white-glove onboarding)',
                'plan' => 'trial',
                'trial_ends_at' => now()->addDays((int) config('services.billing.trial_days', 14)),
            ]);

            User::create([
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'name' => $data['principal_name'],
                'email' => strtolower($data['email']),
                'phone' => $data['principal_phone'],
                'password_hash' => Hash::make($data['password']),
                'role' => 'principal',
                // Phone counts as verified — we just got it from the
                // founder face-to-face. Skips the OTP onboarding step.
                'phone_verified_at' => now(),
                'email_verified_at' => now(),
            ]);
        });

        return redirect()->route('admin.schools.show', $schoolId)
            ->with('toast', __('admin.schools.created.toast', ['name' => $data['school_name']]));
    }

    /**
     * Stamp an audit line into the existing kyc_notes field. Append-only
     * so we keep the history of who decided what and why.
     */
    private static function appendNote(?string $existing, User $actor, string $action, ?string $note): string
    {
        $stamp = now()->format('Y-m-d H:i');
        $line = "[{$stamp}] {$action} by {$actor->name}";
        if ($note) {
            $line .= ': '.$note;
        }

        return $existing ? trim($existing).PHP_EOL.$line : $line;
    }

    /*
    |--------------------------------------------------------------------------
    | Platform-admin operational levers
    |--------------------------------------------------------------------------
    | Each of these writes one row to admin_actions so we have a permanent
    | audit trail of "who comped/extended/suspended what, when, and why."
    | The reason field is required for destructive actions (suspend,
    | extend) and optional for additive ones (comp top-up).
    */

    /**
     * Credit free SMS to a school's top-up balance. Used for support
     * gestures, dispute resolution, or PR ("you had a bad week, here's
     * 500 SMS on us"). Pure margin gift — no Chapa, no money moves.
     *
     * Idempotency: each form submit creates exactly one credit + one
     * audit row. We don't dedupe across submits because gifting twice
     * may be intentional ("yes, give them another 500 too").
     */
    public function compTopup(Request $request, string $school)
    {
        $row = School::findOrFail($school);
        $me = $request->attributes->get('me');

        $data = $request->validate([
            'credits' => 'required|integer|min:1|max:10000',
            'reason' => 'nullable|string|max:500',
        ]);

        // Atomic: balance increment + audit row land together or not at
        // all. Without this an audit failure could leave the comp credit
        // applied with no record of who granted it (or vice versa).
        DB::transaction(function () use ($row, $data, $me) {
            DB::table('schools')->where('id', $row->id)->update([
                'sms_topup_balance' => DB::raw('sms_topup_balance + '.(int) $data['credits']),
                'topup_purchased_at' => now(),
            ]);

            $this->logAdminAction($me, $row, 'comp_topup', [
                'credits' => (int) $data['credits'],
            ], $data['reason'] ?? null);
        });

        return back()->with('toast', __('admin.schools.toast.compTopup', [
            'credits' => number_format((int) $data['credits']),
            'name' => $row->name,
        ]));
    }

    /**
     * Push trial_ends_at forward by N days. Doesn't reset the SMS-cap
     * counter (BillingGate counts SMS lifetime in trial), so if the school
     * is over the trial cap, this won't unblock SMS — extendPeriod is the
     * right lever there.
     */
    public function extendTrial(Request $request, string $school)
    {
        $row = School::findOrFail($school);
        $me = $request->attributes->get('me');

        if ($row->plan !== 'trial') {
            return back()->with('error', __('admin.schools.error.notTrial'));
        }

        $data = $request->validate([
            'days' => 'required|integer|min:1|max:90',
            'reason' => 'required|string|min:3|max:500',
        ]);

        $base = $row->trial_ends_at && $row->trial_ends_at->isFuture()
            ? $row->trial_ends_at
            : now();
        $new = $base->copy()->addDays((int) $data['days']);

        // Capture before-state explicitly. Calling getOriginal() AFTER an
        // update returns the new value (Eloquent syncs originals on save),
        // so the audit row's "previous" field would otherwise equal "new".
        $previous = optional($row->trial_ends_at)->toIso8601String();

        DB::transaction(function () use ($row, $new, $me, $data, $previous) {
            $row->update(['trial_ends_at' => $new]);

            $this->logAdminAction($me, $row, 'extend_trial', [
                'days' => (int) $data['days'],
                'previous' => $previous,
                'new' => $new->toIso8601String(),
            ], $data['reason']);
        });

        return back()->with('toast', __('admin.schools.toast.extendTrial', [
            'days' => $data['days'],
            'date' => $new->format('Y-m-d'),
        ]));
    }

    /**
     * Comp / extend a paid period. Sets plan='school' and pushes
     * current_period_end out by N days. Used for refunds without going
     * through Chapa, for honoring outage credits, or for granting paid
     * access to schools that paid offline (cash). Forces plan to
     * 'school' so a still-trial school becomes paid by this single
     * action — common for "we did the in-person handshake."
     */
    public function extendPeriod(Request $request, string $school)
    {
        $row = School::findOrFail($school);
        $me = $request->attributes->get('me');

        $data = $request->validate([
            'days' => 'required|integer|min:1|max:730',
            'reason' => 'required|string|min:3|max:500',
        ]);

        $base = $row->current_period_end && $row->current_period_end->isFuture()
            ? $row->current_period_end
            : now();
        $new = $base->copy()->addDays((int) $data['days']);

        // See extendTrial() — getOriginal() after update() returns the new
        // value because Eloquent syncs originals on save. Capture both
        // before-fields up front so the audit row reflects reality.
        $previousEnd = optional($row->current_period_end)->toIso8601String();
        $priorPlan = $row->plan;

        DB::transaction(function () use ($row, $new, $me, $data, $previousEnd, $priorPlan) {
            $row->update([
                'plan' => 'school',
                'current_period_end' => $new,
            ]);

            $this->logAdminAction($me, $row, 'extend_period', [
                'days' => (int) $data['days'],
                'previous' => $previousEnd,
                'new' => $new->toIso8601String(),
                'priorPlan' => $priorPlan,
            ], $data['reason']);
        });

        return back()->with('toast', __('admin.schools.toast.extendPeriod', [
            'days' => $data['days'],
            'date' => $new->format('Y-m-d'),
        ]));
    }

    /**
     * Suspend a school — refuses all SMS regardless of plan/cap.
     * Reason is required and surfaced to the principal in the dashboard
     * banner via BillingGate's 'reason' field. Idempotent.
     */
    public function suspend(Request $request, string $school)
    {
        $row = School::findOrFail($school);
        $me = $request->attributes->get('me');

        $data = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        if ($row->suspended_at !== null) {
            return back()->with('error', __('admin.schools.error.alreadySuspended'));
        }

        DB::transaction(function () use ($row, $me, $data) {
            $row->update([
                'suspended_at' => now(),
                'suspended_reason' => $data['reason'],
                'suspended_by' => $me->id,
            ]);

            $this->logAdminAction($me, $row, 'suspend', [], $data['reason']);
        });

        return back()->with('toast', __('admin.schools.toast.suspended', ['name' => $row->name]));
    }

    /**
     * Lift a suspension. Reason is optional but recommended — the audit
     * trail benefits from "why we trusted them again."
     */
    public function unsuspend(Request $request, string $school)
    {
        $row = School::findOrFail($school);
        $me = $request->attributes->get('me');

        $data = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        if ($row->suspended_at === null) {
            return back()->with('error', __('admin.schools.error.notSuspended'));
        }

        $priorReason = $row->suspended_reason;

        DB::transaction(function () use ($row, $me, $data, $priorReason) {
            $row->update([
                'suspended_at' => null,
                'suspended_reason' => null,
                'suspended_by' => null,
            ]);

            $this->logAdminAction($me, $row, 'unsuspend', [
                'priorSuspendedReason' => $priorReason,
            ], $data['reason'] ?? null);
        });

        return back()->with('toast', __('admin.schools.toast.unsuspended', ['name' => $row->name]));
    }

    /**
     * Wipe a school and all its tenant data. Cascades through the FK
     * graph (users, students, classes, sms_messages, announcements,
     * attendance, grades, holidays, subscriptions, tuition_periods,
     * sessions, …) — every school_id column has cascadeOnDelete in the
     * schema, so a single $school->delete() removes everything.
     *
     * Hard guards:
     *   - The platform-admin row is the special tenant for super-admin
     *     users and the audit-log home; never deletable.
     *   - Confirmation: the operator must type the school's exact name
     *     in `confirm_name`. Wrong name aborts before any DB write.
     *   - Reason ≥ 5 chars (audit trail).
     *
     * Audit:
     *   The admin_actions row is written under school_id='platform-admin'
     *   (with the deleted school's id + name in payload) so the trail
     *   survives the cascade — admin_actions.school_id is also
     *   cascadeOnDelete on the deleted row.
     */
    public function destroy(Request $request, string $school)
    {
        $row = School::findOrFail($school);
        $me = $request->attributes->get('me');

        if ($row->id === 'platform-admin') {
            return back()->with('error', __('admin.schools.delete.error.platformRow'));
        }

        $data = $request->validate([
            'reason' => 'required|string|min:5|max:500',
            'confirm_name' => 'required|string',
        ]);

        if (trim($data['confirm_name']) !== $row->name) {
            return back()->with('error', __('admin.schools.delete.error.nameMismatch'));
        }

        // Stash a snapshot before the row is gone — the audit row needs
        // these for downstream forensics and the toast message.
        $snapshot = [
            'deletedSchoolId' => $row->id,
            'deletedSchoolName' => $row->name,
            'deletedSchoolPhone' => $row->phone,
            'plan' => $row->plan,
            'kycStatus' => $row->kyc_status,
            'studentCount' => Student::where('school_id', $row->id)->count(),
            'userCount' => User::where('school_id', $row->id)->count(),
            'smsCount' => SmsMessage::where('school_id', $row->id)->count(),
        ];

        DB::transaction(function () use ($row, $me, $data, $snapshot) {
            // Audit FIRST — and scope it to platform-admin so the FK
            // cascade on admin_actions doesn't take this row out with
            // the school. The action name is intentionally distinct
            // ('delete_school') from the school-scoped admin_actions
            // pattern so it never gets bucketed into a school's tile.
            AdminAction::create([
                'id' => (string) Str::uuid(),
                'admin_id' => $me->id,
                'school_id' => 'platform-admin',
                'action' => 'delete_school',
                'payload' => $snapshot,
                'reason' => $data['reason'],
                'created_at' => now(),
            ]);

            $row->delete();
        });

        return redirect()->route('admin.schools')
            ->with('toast', __('admin.schools.delete.toast.deleted', ['name' => $snapshot['deletedSchoolName']]));
    }

    /**
     * Set the SMS sender ID for one school. The provider (the SMS gateway)
     * requires a registered + approved sender; the admin only flips
     * this column once that approval is in hand. Empty input clears the
     * override (NULL) so the school falls back to the platform default
     * (platform-admin row → services.sms.sender / SMS_SENDER env).
     *
     * Audit row carries before/after so a wrong sender ID is easy to
     * roll back from /admin/schools/{school}#audit.
     */
    public function setSender(Request $request, string $school)
    {
        $row = School::findOrFail($school);
        $me = $request->attributes->get('me');

        $data = $request->validate([
            // Empty string = reset to platform default. Otherwise 3-11
            // alphanumeric chars matches the gateway's accepted sender
            // IDs (and most other Ethiopian gateways).
            'sender' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,11}$/'],
            'reason' => 'required|string|min:3|max:500',
        ]);

        $newSender = trim((string) ($data['sender'] ?? ''));
        $previous = $row->sms_sender;
        $persisted = $newSender === '' ? null : $newSender;

        DB::transaction(function () use ($row, $persisted, $previous, $me, $data) {
            $row->update(['sms_sender' => $persisted]);

            $this->logAdminAction($me, $row, 'set_sender', [
                'previous' => $previous,
                'new' => $persisted,
            ], $data['reason']);
        });

        return back()->with('toast', __('admin.schools.toast.senderUpdated', [
            'name' => $row->name,
            'sender' => $persisted ?? __('admin.schools.sender.platformDefault'),
        ]));
    }

    /**
     * Toggle the per-school chapa_sandbox flag. ON routes every checkout
     * the school initiates through Chapa's TEST keys; OFF restores live
     * key routing. Used by sales for demo schools where you want the
     * full Subscribe → checkout → school-active flow without moving
     * real money. Audit-logged with before/after.
     *
     * In-flight Subscriptions started before the flip keep using the
     * key set they were initialized with — see Subscription.is_sandbox
     * (frozen at init in ChapaService).
     */
    public function setChapaSandbox(Request $request, string $school)
    {
        $row = School::findOrFail($school);
        $me = $request->attributes->get('me');

        $data = $request->validate([
            'sandbox' => 'required|boolean',
            'reason' => 'required|string|min:3|max:500',
        ]);

        $previous = (bool) $row->chapa_sandbox;
        $next = (bool) $data['sandbox'];

        if ($previous === $next) {
            return back()->with('toast', __('admin.schools.toast.chapaSandboxNoop'));
        }

        DB::transaction(function () use ($row, $next, $previous, $me, $data) {
            $row->update(['chapa_sandbox' => $next]);

            $this->logAdminAction($me, $row, 'set_chapa_sandbox', [
                'previous' => $previous,
                'new' => $next,
            ], $data['reason']);
        });

        return back()->with('toast', __(
            $next ? 'admin.schools.toast.chapaSandboxOn' : 'admin.schools.toast.chapaSandboxOff',
            ['name' => $row->name]
        ));
    }

    /**
     * Bulk-apply a sender ID to many schools in one POST. Admin selects
     * schools via checkbox on /admin/schools and submits a single
     * sender + reason. Each school gets its own audit row so the
     * trail mirrors the per-school path — bulk is a convenience, not
     * a different operation.
     *
     * Idempotent at the row level — re-applying the same sender to a
     * school that already has it still writes an audit entry (the
     * "no-op" attestation can matter during compliance review).
     */
    public function setSenderBulk(Request $request)
    {
        $me = $request->attributes->get('me');

        $data = $request->validate([
            'sender' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,11}$/'],
            'school_ids' => 'required|array|min:1|max:500',
            'school_ids.*' => 'required|string',
            'reason' => 'required|string|min:3|max:500',
        ]);

        $newSender = trim((string) ($data['sender'] ?? ''));
        $persisted = $newSender === '' ? null : $newSender;

        // Pull only schools that exist + aren't the internal platform
        // row. Doing the SELECT first lets us write per-school audit
        // rows even when the bulk UPDATE is one statement.
        $schools = School::whereIn('id', $data['school_ids'])
            ->where('id', '!=', 'platform-admin')
            ->get(['id', 'name', 'sms_sender']);

        if ($schools->isEmpty()) {
            return back()->with('error', __('admin.schools.error.noBulkTargets'));
        }

        DB::transaction(function () use ($schools, $persisted, $me, $data) {
            School::whereIn('id', $schools->pluck('id'))
                ->update(['sms_sender' => $persisted]);

            $this->logAdminActionsBulk(
                $me,
                $schools->map(fn ($row) => [
                    'school' => $row,
                    'payload' => ['previous' => $row->sms_sender, 'new' => $persisted],
                ])->all(),
                'set_sender_bulk',
                $data['reason'],
            );
        });

        return back()->with('toast', __('admin.schools.toast.senderBulkUpdated', [
            'count' => $schools->count(),
            'sender' => $persisted ?? __('admin.schools.sender.platformDefault'),
        ]));
    }

    /**
     * Set the platform-wide default sender. Persists onto the internal
     * `platform-admin` school row's sms_sender column — School::platformDefaultSender()
     * reads it back ahead of the env-driven config('services.sms.sender'), so flipping
     * this value re-routes every school with a NULL sms_sender column without restart
     * or .env edit.
     *
     * Same validation shape as setSender() — the gateway's accepted format
     * doesn't change just because the sender is platform-wide. Empty
     * resets to NULL, which makes platformDefaultSender() fall through
     * to the env-driven config (or null if unset, which causes every
     * send to refuse with sms.error.senderNotAllocated).
     *
     * Audited under action `set_platform_sender`. The admin_actions row is
     * scoped to the platform-admin school so a compliance review can pull
     * the full history of platform-default rotations from a single school's
     * audit page.
     */
    public function setPlatformSender(Request $request)
    {
        $me = $request->attributes->get('me');

        $data = $request->validate([
            'sender' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,11}$/'],
            'reason' => 'required|string|min:3|max:500',
        ]);

        $row = School::findOrFail('platform-admin');
        $newSender = trim((string) ($data['sender'] ?? ''));
        $previous = $row->sms_sender;
        $persisted = $newSender === '' ? null : $newSender;

        DB::transaction(function () use ($row, $persisted, $previous, $me, $data) {
            $row->update(['sms_sender' => $persisted]);

            $this->logAdminAction($me, $row, 'set_platform_sender', [
                'previous' => $previous,
                'new' => $persisted,
            ], $data['reason']);
        });

        return back()->with('toast', __('admin.schools.toast.platformSenderUpdated', [
            'sender' => $persisted ?? __('admin.schools.sender.envFallback'),
        ]));
    }

    /** Single source of truth for writing audit rows. Keeps payloads consistent. */
    private function logAdminAction(User $admin, School $school, string $action, array $payload, ?string $reason): void
    {
        AdminAction::create([
            'admin_id' => $admin->id,
            'school_id' => $school->id,
            'action' => $action,
            'payload' => $payload,
            'reason' => $reason ? mb_substr($reason, 0, 500) : null,
            'created_at' => now(),
        ]);
    }

    /**
     * Batch form of logAdminAction. setSenderBulk() accepts up to 500
     * schools and previously wrote one INSERT per school inside the same
     * transaction, so the audit trail — not the actual UPDATE — dominated
     * the request and held the transaction open for the whole run. One
     * multi-row INSERT writes the same rows.
     *
     * `payload` is json_encoded by hand because insert() bypasses
     * Eloquent's 'array' cast; `created_at` is stamped once so every row
     * in the batch shares the operation's timestamp.
     *
     * @param  array<int,array{school:School, payload:array<string,mixed>}>  $entries
     */
    private function logAdminActionsBulk(User $admin, array $entries, string $action, ?string $reason): void
    {
        if (empty($entries)) {
            return;
        }

        $now = now();
        $truncatedReason = $reason ? mb_substr($reason, 0, 500) : null;

        AdminAction::insert(array_map(fn ($e) => [
            'admin_id' => $admin->id,
            'school_id' => $e['school']->id,
            'action' => $action,
            'payload' => json_encode($e['payload']),
            'reason' => $truncatedReason,
            'created_at' => $now,
        ], $entries));
    }
}

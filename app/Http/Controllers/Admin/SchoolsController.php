<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SmsService;
use App\Support\EthiopianPhone;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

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

        $graceCutoff = now()->subDays(\App\Services\BillingGate::GRACE_DAYS);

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
            'name'   => $base->orderBy('name'),
            default  => $base
                ->orderByRaw("FIELD(kyc_status, 'pending', 'rejected', 'verified')")
                ->orderBy('created_at'),
        };

        $schools = $base->paginate(15)->withQueryString();

        // Decorate each row in one batch — student counts + principal phone.
        // Avoids N+1 across the page.
        $schoolIds = $schools->pluck('id');
        $studentCounts = \App\Models\Student::whereIn('school_id', $schoolIds)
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

        $schools->getCollection()->each(function ($s) use ($studentCounts, $principalPhones) {
            $s->student_count = (int) ($studentCounts[$s->id] ?? 0);
            $p = $principalPhones[$s->id] ?? null;
            $s->principal_name  = $p->name  ?? null;
            $s->principal_phone = $p->phone ?? null;
            $s->principal_email = $p->email ?? null;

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

        return view('admin.schools.index', [
            'schools'        => $schools,
            'status'         => $status,
            'attention'      => $attention,
            'attentionCount' => $attentionCount,
            'sort'           => $sort,
            'q'              => $q,
            'counts'         => array_merge(
                ['pending' => 0, 'verified' => 0, 'rejected' => 0],
                array_map('intval', $counts)
            ),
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
            if (! $end) return ['label' => 'trial', 'days' => 0, 'urgent' => false];
            $days = (int) ceil($now->diffInSeconds($end, false) / 86400);
            return [
                'label' => $end->isPast() ? 'trial_expired' : 'trial',
                'days'  => max(0, $days),
                'urgent'=> $end->isPast(),
            ];
        }

        $end = $s->current_period_end;
        if (! $end) return ['label' => 'paid_expired', 'days' => 0, 'urgent' => true];

        $days = (int) ceil($now->diffInSeconds($end, false) / 86400);
        $graceEnd = $end->copy()->addDays(\App\Services\BillingGate::GRACE_DAYS);

        if ($end->isFuture()) return ['label' => 'paid', 'days' => max(0, $days), 'urgent' => false];
        if ($graceEnd->isFuture()) return ['label' => 'paid_grace', 'days' => 0, 'urgent' => true];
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

        return view('admin.schools.show', [
            'school'      => $row,
            'principal'   => $principal,
            'studentCount'=> $studentCount,
            'subs'        => $subs,
            'smsTotals'   => $smsTotals,
        ]);
    }

    public function verify(Request $request, string $school, SmsService $sms)
    {
        $me  = $request->attributes->get('me');
        $row = School::findOrFail($school);

        $data = $request->validate([
            'note' => 'nullable|string|max:500',
        ]);

        $row->update([
            'kyc_status'      => 'verified',
            'kyc_verified_at' => now(),
            'kyc_verified_by' => $me->id,
            'kyc_notes'       => self::appendNote($row->kyc_notes, $me, 'verified', $data['note'] ?? null),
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
                        'name'       => explode(' ', $principal->name)[0] ?? $principal->name,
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
        $me  = $request->attributes->get('me');
        $row = School::findOrFail($school);

        $data = $request->validate([
            'note' => 'required|string|min:5|max:500',
        ]);

        $row->update([
            'kyc_status'      => 'rejected',
            'kyc_verified_at' => null,
            'kyc_verified_by' => $me->id,
            'kyc_notes'       => self::appendNote($row->kyc_notes, $me, 'rejected', $data['note']),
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
                        'name'       => explode(' ', $principal->name)[0] ?? $principal->name,
                        'schoolName' => $row->name,
                        'reason'     => mb_substr($data['note'], 0, 80),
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

    public function store(Request $request)
    {
        // Same phone-normalize pre-validate dance as the public signup
        // so any reasonable Ethiopian shape lands as canonical 0XXXXXXXXX.
        foreach (['school_phone', 'principal_phone'] as $field) {
            if ($raw = $request->input($field)) {
                $n = EthiopianPhone::normalize($raw);
                if ($n) $request->merge([$field => $n]);
            }
        }

        $data = $request->validate([
            'school_name'     => 'required|string|max:255',
            'school_phone'    => 'required|regex:/^0\d{9}$/',
            'license_number'  => 'required|string|max:64',
            'region'          => 'required|in:'.implode(',', \App\Http\Controllers\AuthController::REGIONS),
            'city'            => 'required|string|max:64',
            'principal_name'  => 'required|string|max:255',
            'principal_phone' => 'required|regex:/^0\d{9}$/',
            'email'           => 'required|email|max:320|unique:users,email',
            'password'        => ['required', 'string', Password::defaults()],
        ]);

        $me = $request->attributes->get('me');
        $schoolId = (string) Str::uuid();

        DB::transaction(function () use ($data, $schoolId, $me) {
            School::create([
                'id'              => $schoolId,
                'name'            => $data['school_name'],
                'phone'           => $data['school_phone'],
                'license_number'  => $data['license_number'],
                'region'          => $data['region'],
                'city'            => $data['city'],
                // Auto-verified: super-admin vouched for them by hand.
                'kyc_status'      => 'verified',
                'kyc_verified_at' => now(),
                'kyc_verified_by' => $me->id,
                'kyc_notes'       => '['.now()->format('Y-m-d H:i').'] created + verified by '
                                     .$me->name.' (white-glove onboarding)',
                'plan'            => 'trial',
                'trial_ends_at'   => now()->addDays(14),
            ]);

            User::create([
                'id'                => (string) Str::uuid(),
                'school_id'         => $schoolId,
                'name'              => $data['principal_name'],
                'email'             => strtolower($data['email']),
                'phone'             => $data['principal_phone'],
                'password_hash'     => Hash::make($data['password']),
                'role'              => 'principal',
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
        $line  = "[{$stamp}] {$action} by {$actor->name}";
        if ($note) $line .= ': '.$note;
        return $existing ? trim($existing).PHP_EOL.$line : $line;
    }
}

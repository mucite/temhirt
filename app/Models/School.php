<?php

namespace App\Models;

use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class School extends Model
{
    use HasUuids;

    protected $table = 'schools';

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'name', 'phone', 'address', 'sms_sender',
        'license_number', 'region', 'city', 'school_type',
        'kyc_status', 'kyc_verified_at', 'kyc_verified_by', 'kyc_notes',
        'subjects', 'grade_levels', 'sections', 'class_days',
        'plan', 'trial_ends_at', 'current_period_end', 'created_at',
        'sms_topup_balance', 'topup_purchased_at',
        'suspended_at', 'suspended_reason', 'suspended_by', 'admin_notes',
        'last_urgent_sms_at', 'chapa_sandbox',
    ];

    protected $casts = [
        'trial_ends_at' => 'datetime',
        'current_period_end' => 'datetime',
        'kyc_verified_at' => 'datetime',
        'created_at' => 'datetime',
        'topup_purchased_at' => 'datetime',
        'sms_topup_balance' => 'integer',
        'suspended_at' => 'datetime',
        'last_urgent_sms_at' => 'datetime',
        'chapa_sandbox' => 'boolean',
        'subjects' => 'array',
        'grade_levels' => 'array',
        'sections' => 'array',
        'class_days' => 'array',
    ];

    /**
     * Default school week — Monday through Friday in Carbon-day-of-week
     * encoding (0=Sun … 6=Sat). Matches the standard Ethiopian primary
     * school week: regular classes Mon–Fri, weekend off. Some schools
     * add Saturday for extras / tutoring; they switch class_days to
     * [1,2,3,4,5,6] in Settings → School.
     *
     * The SMS gate is intentionally *broader* — it pauses Sunday only,
     * so a school that runs Saturday extras can still send SMS. Schools
     * on the default Mon–Fri schedule simply don't generate Saturday
     * traffic because attendance / class-day-gated flows skip those days.
     */
    public const DEFAULT_CLASS_DAYS = [1, 2, 3, 4, 5];

    /**
     * Hard upper bound on active students per school. Sized to the largest
     * school we onboard on the current shared-hosting plan; lifting it
     * means revisiting attendance/grades/SMS volume against the host quota.
     */
    public const STUDENT_CAP = 800;

    /** Active student count for this school — what the cap is measured against. */
    public function activeStudentCount(): int
    {
        return Student::where('school_id', $this->id)
            ->where('is_active', true)
            ->count();
    }

    /** True when adding (or reactivating) one more active student would exceed STUDENT_CAP. */
    public function isAtStudentCap(): bool
    {
        return $this->activeStudentCount() >= self::STUDENT_CAP;
    }

    public function effectiveClassDays(): array
    {
        $d = $this->class_days;
        if (! is_array($d) || empty($d)) {
            return self::DEFAULT_CLASS_DAYS;
        }
        $clean = collect($d)->map(fn ($x) => (int) $x)
            ->filter(fn ($x) => $x >= 0 && $x <= 6)
            ->unique()->values()->all();

        return empty($clean) ? self::DEFAULT_CLASS_DAYS : $clean;
    }

    /** Per-instance cache of holiday dates so isClassDay() doesn't re-query
     *  on each call within the same request. Populated lazily on first hit. */
    private ?array $holidayDateCache = null;

    private function holidayDateSet(): array
    {
        if ($this->holidayDateCache !== null) {
            return $this->holidayDateCache;
        }
        // Run outside the tenant scope so isClassDay() returns the correct
        // answer in CLI / cron / webhook paths where TenantContext is unset
        // (or set to a different school). The where('school_id', ...) below
        // is the actual tenant guard.
        $rows = TenantContext::runWithout(
            fn () => Holiday::where('school_id', $this->id)->pluck('date')->all()
        );

        return $this->holidayDateCache = array_flip($rows);
    }

    /**
     * True when the given date falls on a class day for this school.
     * Combines two rules:
     *   1. The date's weekday must be in the school's weekly schedule
     *      (default Mon–Fri; configurable in Settings → School).
     *   2. The date itself must NOT be in the holidays table — Easter,
     *      Meskel, in-service training days, etc.
     *
     * Anchored to Africa/Addis_Ababa so a server in any timezone returns
     * the same answer for the same wall-clock date.
     */
    public function isClassDay(\DateTimeInterface $date): bool
    {
        $d = CarbonImmutable::instance($date)->setTimezone('Africa/Addis_Ababa');
        if (! in_array($d->dayOfWeek, $this->effectiveClassDays(), true)) {
            return false;
        }

        return ! isset($this->holidayDateSet()[$d->toDateString()]);
    }

    public function isKycVerified(): bool
    {
        return $this->kyc_status === 'verified';
    }

    /**
     * The sender ID to use when sending SMS for this school, or null when
     * the column is unset (NULL or empty after trim). Callers fall through
     * to platformDefaultSender() in that case.
     */
    public function effectiveSmsSender(): ?string
    {
        $s = trim((string) $this->sms_sender);

        return $s === '' ? null : $s;
    }

    /**
     * The platform-wide default sender, used when a school's
     * effectiveSmsSender() returns null. Reads the internal
     * `platform-admin` school row's column first — that's the
     * admin-editable value set on /admin/schools — and falls back to
     * the env-driven `services.sms.sender` (SMS_SENDER) only when no
     * admin override has been written. Returns null when neither is
     * configured (no caller has the right to make one up — refusing is
     * the right answer). No caching: it's one indexed PK lookup per
     * send, and caching would persist across tests under RefreshDatabase.
     */
    public static function platformDefaultSender(): ?string
    {
        $custom = static::find('platform-admin')?->effectiveSmsSender();
        if ($custom !== null) {
            return $custom;
        }

        $env = trim((string) config('services.sms.sender', ''));

        return $env === '' ? null : $env;
    }

    /**
     * Subjects this school uses for grading at a given grade level. The
     * `subjects` JSON column is keyed by grade level (e.g. "4", "5", "12"),
     * because curriculum varies by grade — but not by section (4A vs 4B
     * take the same subjects).
     *
     * Falls back to platform defaults when the grade level has no entry,
     * or when no grade level is supplied at all.
     *
     * @return array<int,string>
     */
    public function effectiveSubjects(?string $gradeLevel = null): array
    {
        $all = is_array($this->subjects) ? $this->subjects : [];
        if ($gradeLevel !== null && isset($all[$gradeLevel]) && is_array($all[$gradeLevel])) {
            $list = array_values(array_filter(array_map('trim', $all[$gradeLevel])));
            if (! empty($list)) {
                return $list;
            }
        }

        // Platform defaults — keep in sync with App\Sms\Subjects::EN_TO_AM keys.
        return ['Mathematics', 'English', 'Science', 'Amharic', 'Social Studies', 'Art', 'Physical Education'];
    }

    /**
     * Return the subset of the given names that's currently on the
     * catalog for the given grade level. Match is case-insensitive;
     * input order and casing are preserved. Used at write-time to
     * keep teacher_classes and accepted-invite assignments from
     * referencing subjects that were renamed or removed.
     *
     * @param  array<int,string>  $subjects
     * @return array<int,string>
     */
    public function filterToCatalog(?string $gradeLevel, array $subjects): array
    {
        $allowedLower = array_map('mb_strtolower', $this->effectiveSubjects($gradeLevel));

        return array_values(array_filter(
            $subjects,
            fn ($s) => in_array(mb_strtolower((string) $s), $allowedLower, true),
        ));
    }

    /**
     * True if the school has saved a non-empty list for the given grade
     * (or, when no grade is given, for at least one grade level).
     */
    public function hasCustomSubjects(?string $gradeLevel = null): bool
    {
        if (! is_array($this->subjects)) {
            return false;
        }
        if ($gradeLevel !== null) {
            $list = $this->subjects[$gradeLevel] ?? [];

            return is_array($list) && count(array_filter($list)) > 0;
        }
        foreach ($this->subjects as $list) {
            if (is_array($list) && count(array_filter($list)) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Grade levels this school teaches (e.g. ["1","2","3","4","5"]).
     * When empty, the class form falls back to free-text grade entry.
     *
     * @return array<int,string>
     */
    public function effectiveGradeLevels(): array
    {
        return is_array($this->grade_levels)
            ? array_values(array_filter(array_map(fn ($g) => trim((string) $g), $this->grade_levels)))
            : [];
    }

    /**
     * Section labels (e.g. ["A","B","C"]). Falls back to a sensible default
     * so even brand-new schools have a non-empty picker.
     *
     * @return array<int,string>
     */
    public function effectiveSections(): array
    {
        $list = is_array($this->sections)
            ? array_values(array_filter(array_map(fn ($s) => trim((string) $s), $this->sections)))
            : [];

        return ! empty($list) ? $list : ['A', 'B'];
    }

    public function hasCustomGradeLevels(): bool
    {
        return is_array($this->grade_levels) && count(array_filter($this->grade_levels)) > 0;
    }

    public function hasCustomSections(): bool
    {
        return is_array($this->sections) && count(array_filter($this->sections)) > 0;
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    public function announcements(): HasMany
    {
        return $this->hasMany(Announcement::class);
    }

    public function smsMessages(): HasMany
    {
        return $this->hasMany(SmsMessage::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}

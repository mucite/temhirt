<?php

namespace App\Models;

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
        'subjects', 'grade_levels', 'sections',
        'plan', 'trial_ends_at', 'current_period_end', 'created_at',
    ];

    protected $casts = [
        'trial_ends_at'      => 'datetime',
        'current_period_end' => 'datetime',
        'kyc_verified_at'    => 'datetime',
        'created_at'         => 'datetime',
        'subjects'           => 'array',
        'grade_levels'       => 'array',
        'sections'           => 'array',
    ];

    public function isKycVerified(): bool
    {
        return $this->kyc_status === 'verified';
    }

    /**
     * The sender ID to use when sending SMS for this school, or null to fall
     * back to the platform default. The legacy 'SCHOOL' placeholder counts as
     * "not configured" so existing rows cleanly fall back without a migration.
     */
    public function effectiveSmsSender(): ?string
    {
        $s = trim((string) $this->sms_sender);
        return ($s === '' || $s === 'SCHOOL') ? null : $s;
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
            if (! empty($list)) return $list;
        }
        // Platform defaults — keep in sync with App\Sms\Subjects::EN_TO_AM keys.
        return ['Mathematics', 'English', 'Science', 'Amharic', 'Social Studies', 'Art', 'Physical Education'];
    }

    /**
     * True if the school has saved a non-empty list for the given grade
     * (or, when no grade is given, for at least one grade level).
     */
    public function hasCustomSubjects(?string $gradeLevel = null): bool
    {
        if (! is_array($this->subjects)) return false;
        if ($gradeLevel !== null) {
            $list = $this->subjects[$gradeLevel] ?? [];
            return is_array($list) && count(array_filter($list)) > 0;
        }
        foreach ($this->subjects as $list) {
            if (is_array($list) && count(array_filter($list)) > 0) return true;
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

    public function users():        HasMany { return $this->hasMany(User::class); }
    public function classes():      HasMany { return $this->hasMany(SchoolClass::class); }
    public function students():     HasMany { return $this->hasMany(Student::class); }
    public function announcements():HasMany { return $this->hasMany(Announcement::class); }
    public function smsMessages():  HasMany { return $this->hasMany(SmsMessage::class); }
    public function subscriptions():HasMany { return $this->hasMany(Subscription::class); }
}

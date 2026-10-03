<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class User extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'school_id', 'name', 'email', 'phone',
        'password_hash', 'role', 'deactivated_at', 'deactivated_by',
        'phone_verified_at', 'email_verified_at',
        'totp_secret', 'totp_enabled_at', 'totp_recovery',
        'created_at',
    ];

    protected $hidden = ['password_hash', 'totp_secret', 'totp_recovery'];

    protected $casts = [
        'created_at' => 'datetime',
        'deactivated_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'email_verified_at' => 'datetime',
        'totp_enabled_at' => 'datetime',
        // Encrypted at rest — even if the DB leaks, the secret + recovery
        // hashes aren't useful. Cast handles encrypt/decrypt transparently.
        'totp_secret' => 'encrypted',
        'totp_recovery' => 'encrypted:array',
    ];

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    public function isPhoneVerified(): bool
    {
        return $this->phone_verified_at !== null;
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'teacher_classes', 'teacher_id', 'class_id')
            ->withPivot('is_primary', 'subjects', 'created_at');
    }

    public function isPrincipal(): bool
    {
        return in_array($this->role, ['principal', 'admin'], true);
    }

    /** Platform operator (sees every school, gates KYC, runs the business). */
    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /**
     * Sales actor — narrow admin-panel access for onboarding new schools
     * and running demos. Can list/create/approve schools and flip the
     * Chapa sandbox toggle; locked out of sender writes, suspension,
     * comp top-ups, plan extensions, deletion, and the queue dashboard.
     */
    public function isSales(): bool
    {
        // phpstan reads the role docblock as the historical enum union
        // and flags 'sales' as never-equal. The new role is real (added
        // by the sales-role migration); ignore the false positive.
        // @phpstan-ignore-next-line identical.alwaysFalse
        return $this->role === 'sales';
    }

    /**
     * Either flavour of platform-admin actor — super-admin or sales.
     * Used by AuthSchool to bypass tenant scoping (neither belongs to
     * an operational school) and by the AdminStaff middleware to gate
     * the shared admin-panel routes.
     */
    public function isAdminStaff(): bool
    {
        return $this->isSuperAdmin() || $this->isSales();
    }

    /** True once the user has completed TOTP enrollment. */
    public function hasTotpEnabled(): bool
    {
        return $this->totp_enabled_at !== null && ! empty($this->totp_secret);
    }
}

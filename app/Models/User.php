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

    /** True once the user has completed TOTP enrollment. */
    public function hasTotpEnabled(): bool
    {
        return $this->totp_enabled_at !== null && ! empty($this->totp_secret);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invite extends Model
{
    use BelongsToSchool;

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'school_id', 'email', 'name', 'role',
        'invited_by', 'accepted_at', 'cancelled_at', 'cancelled_by',
        'expires_at', 'assigned_classes', 'created_at',
    ];

    protected $casts = [
        'accepted_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * Look-up key for a raw join token.
     *
     * `id` stores the SHA-256 of the token, never the token itself, so a
     * leaked invites table is inert — see the hash_invite_tokens
     * migration. Every read and write of an invite goes through here so
     * the two can't drift.
     *
     * SHA-256 rather than a password hash because the token is 48 random
     * characters (~285 bits): there is nothing to brute force, and a slow
     * KDF would just add latency to the join page.
     */
    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Pending, uncancelled, unexpired invite for a raw token, if any. */
    public static function findPendingByToken(string $token): ?self
    {
        $invite = static::where('id', self::tokenHash($token))
            ->whereNull('accepted_at')
            ->whereNull('cancelled_at')
            ->first();

        return $invite && $invite->expires_at->isFuture() ? $invite : null;
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}

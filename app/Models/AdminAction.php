<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit log row for platform-admin operations.
 *
 * @see database/migrations/2026_04_27_030000_create_admin_actions_table.php
 */
class AdminAction extends Model
{
    protected $table = 'admin_actions';

    public $timestamps = false;

    protected $fillable = ['admin_id', 'school_id', 'action', 'payload', 'reason', 'created_at'];

    protected $casts = [
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class, 'school_id');
    }
}

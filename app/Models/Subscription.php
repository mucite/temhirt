<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\BelongsToSchool;

class Subscription extends Model
{
    use BelongsToSchool;

    public $timestamps = false;
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id', 'school_id', 'plan', 'amount', 'currency', 'status',
        'provider_ref', 'checkout_url', 'checkout_expires_at',
        'period_end', 'initiated_by', 'created_at', 'paid_at',
    ];

    protected $casts = [
        'amount'              => 'float',
        'period_end'          => 'datetime',
        'created_at'          => 'datetime',
        'paid_at'             => 'datetime',
        'checkout_expires_at' => 'datetime',
    ];

    public function school(): BelongsTo { return $this->belongsTo(School::class); }
}

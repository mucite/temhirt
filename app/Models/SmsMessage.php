<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsMessage extends Model
{
    use BelongsToSchool;
    use HasUuids;

    protected $table = 'sms_messages';

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'school_id', 'recipient_name', 'recipient_phone', 'body',
        'segments', 'type', 'status', 'provider_ref', 'error_message', 'provider_error',
        'related_id', 'sent_by', 'created_at', 'sent_at', 'scheduled_for',
    ];

    protected $casts = [
        'segments' => 'integer',
        'created_at' => 'datetime',
        'sent_at' => 'datetime',
        'scheduled_for' => 'datetime',
    ];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}

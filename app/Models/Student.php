<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Student extends Model
{
    use BelongsToSchool;
    use HasUuids;

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'school_id', 'class_id', 'name', 'parent_name', 'parent_phone',
        'parent_language', 'tuition_overdue', 'tuition_note',
        'is_active', 'created_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'tuition_overdue' => 'boolean',
        'created_at' => 'datetime',
    ];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function class_(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function grades(): HasMany
    {
        return $this->hasMany(Grade::class);
    }

    /**
     * All tuition periods this student has ever owed, paid or unpaid.
     * Filter `->whereNull('cleared_at')` for currently outstanding;
     * `->whereNotNull('cleared_at')` for the payment history. The
     * boolean students.tuition_overdue is a denormalized index of
     * "any uncleared periods exist" — derived from this relation.
     */
    public function tuitionPeriods(): HasMany
    {
        return $this->hasMany(TuitionPeriod::class);
    }

    /**
     * Build the recipient dict that SmsService::sendPerRecipient (and the
     * broadcast path, which ignores the extra keys) expects. The mapping
     * `parent_* → recipient_*` was previously written inline in three
     * controllers (attendance absent_alert, tuition reminders,
     * announcements). Co-locating it on the model means future schema
     * changes (e.g. adding a recipient_role field) touch one place.
     *
     * @param  array<string,mixed>  $vars  per-recipient template vars
     * @return array{name:string, phone:string, language:string, vars:array<string,mixed>, relatedId:string}
     */
    public function toSmsRecipient(array $vars = []): array
    {
        return [
            'name' => $this->parent_name,
            'phone' => $this->parent_phone,
            'language' => $this->parent_language ?? 'am',
            'vars' => $vars,
            'relatedId' => $this->id,
        ];
    }
}

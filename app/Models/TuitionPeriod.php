<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per period a student owes tuition for. Replaces the old
 * boolean-on-students model; the `students.tuition_overdue` flag is
 * still updated as a derived index ("any uncleared periods exist?")
 * so existing filter queries keep working without rewrites.
 *
 * cleared_at = null  → still owing
 * cleared_at != null → paid (with timestamp + which admin cleared it)
 *
 * BelongsToSchool keeps cross-tenant queries safe; an index on
 * (student_id, cleared_at) drives both the recompute path and the
 * reminder template's "list owed periods" lookup.
 */
class TuitionPeriod extends Model
{
    use BelongsToSchool;
    use HasUuids;

    protected $table = 'tuition_periods';

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'school_id', 'student_id', 'period_label', 'amount', 'note',
        'marked_at', 'cleared_at', 'cleared_by', 'created_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'marked_at' => 'datetime',
        'cleared_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}

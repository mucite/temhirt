<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Mapped to the `classes` table — `Class` is reserved in PHP. */
class SchoolClass extends Model
{
    use BelongsToSchool;
    use HasUuids;

    protected $table = 'classes';

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['id', 'school_id', 'name', 'grade_level', 'section', 'created_at'];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    /**
     * Section and uniqueness key kept in step on every save, whatever path saved it — the settings
     * form, a seeder, a test. The unique index on (school_id, normalized_key) is what actually
     * refuses a duplicate; this only makes sure the key is always there to be refused.
     */
    protected static function booted(): void
    {
        static::saving(function (SchoolClass $class) {
            $section = strtoupper(trim((string) $class->section));
            if ($section === '') {
                $section = self::sectionFromName((string) $class->name);
            }
            $class->section = $section;
            $class->normalized_key = self::keyFor($class->grade_level, $section);
        });
    }

    /** "A" from "Grade 4A" or "Grade 4 a"; '' when the name ends in no section letters. */
    public static function sectionFromName(string $name): string
    {
        return preg_match('/\d\s*([A-Za-z]{1,8})\s*$/', $name, $m) ? strtoupper($m[1]) : '';
    }

    /** grade|SECTION, uppercased with spaces removed, or null without a grade. */
    public static function keyFor(?string $grade, string $section): ?string
    {
        $grade = strtoupper((string) preg_replace('/\s+/', '', (string) $grade));
        if ($grade === '') {
            return null;
        }

        return $grade.'|'.strtoupper((string) preg_replace('/\s+/', '', $section));
    }

    /**
     * The name a class is shown and stored under: "Grade 4A", "Grade 4" without a section, and
     * "Grade KG A" where the grade ends in a letter and running them together would read as one word.
     */
    public static function nameFor(string $grade, string $section): string
    {
        $grade = trim($grade);
        $section = strtoupper(trim($section));
        $gap = $section !== '' && ! ctype_digit(substr($grade, -1)) ? ' ' : '';

        return 'Grade '.$grade.$gap.$section;
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class, 'class_id');
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(Attendance::class, 'class_id');
    }

    public function grades(): HasMany
    {
        return $this->hasMany(Grade::class, 'class_id');
    }

    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'teacher_classes', 'class_id', 'teacher_id')
            ->withPivot('is_primary');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Invite;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * When the principal saves the school subject catalog, teacher_classes
 * rows that reference now-removed/renamed subjects should be pruned. The
 * pivot has no FK to a subjects table — it stores a JSON array of name
 * strings — so without the sweep, removed names would linger and the
 * GradesController fallback would surface stale subjects to teachers.
 */
class SubjectsCatalogSweepTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{school: School, principal: User, teacher: User, class: SchoolClass}
     */
    private function seedSchoolWithTeacher(string $gradeLevel = '4'): array
    {
        $ctx = $this->actingAsPrincipal([
            'school' => ['subjects' => [$gradeLevel => ['Mathematics', 'English', 'Science']]],
            'class' => ['grade_level' => $gradeLevel],
        ]);
        $school = $ctx['school'];
        $principal = $ctx['user'];
        $class = $ctx['class'];

        $teacher = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => 'Teacher One',
            'email' => 't1@example.test',
            'phone' => '0911000444',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'teacher',
            'phone_verified_at' => now(),
            'created_at' => now(),
        ]);

        return compact('school', 'principal', 'teacher', 'class');
    }

    private function assignTeacherSubjects(User $teacher, SchoolClass $class, ?array $subjects): void
    {
        DB::table('teacher_classes')->updateOrInsert(
            ['teacher_id' => $teacher->id, 'class_id' => $class->id],
            [
                'is_primary' => 0,
                'subjects' => $subjects === null ? null : json_encode($subjects),
                'created_at' => now(),
            ],
        );
    }

    private function teacherSubjects(User $teacher, SchoolClass $class): ?array
    {
        $row = DB::table('teacher_classes')
            ->where('teacher_id', $teacher->id)
            ->where('class_id', $class->id)
            ->first();
        if ($row === null || $row->subjects === null) {
            return null;
        }

        return json_decode((string) $row->subjects, true);
    }

    public function test_removing_subject_prunes_it_from_teacher_assignments(): void
    {
        $ctx = $this->seedSchoolWithTeacher();
        $this->assignTeacherSubjects($ctx['teacher'], $ctx['class'], ['Mathematics', 'Science']);

        // Principal removes "Science" from grade 4.
        $res = $this->post('/settings/subjects', [
            'subjects' => ['4' => ['Mathematics', 'English']],
        ]);
        $res->assertRedirect();

        $this->assertSame(['Mathematics'], $this->teacherSubjects($ctx['teacher'], $ctx['class']));
    }

    public function test_renaming_subject_prunes_old_name(): void
    {
        $ctx = $this->seedSchoolWithTeacher();
        $this->assignTeacherSubjects($ctx['teacher'], $ctx['class'], ['Science', 'Mathematics']);

        // Rename "Science" → "Natural Science".
        $this->post('/settings/subjects', [
            'subjects' => ['4' => ['Mathematics', 'English', 'Natural Science']],
        ])->assertRedirect();

        // Old name removed; new name not auto-assigned (the principal
        // still has to grant it to the teacher explicitly).
        $this->assertSame(['Mathematics'], $this->teacherSubjects($ctx['teacher'], $ctx['class']));
    }

    public function test_emptying_teacher_list_falls_back_to_null(): void
    {
        $ctx = $this->seedSchoolWithTeacher();
        $this->assignTeacherSubjects($ctx['teacher'], $ctx['class'], ['Science']);

        // Removing "Science" leaves the teacher with nothing → NULL means
        // "no explicit restriction" (inherits the school's current list).
        $this->post('/settings/subjects', [
            'subjects' => ['4' => ['Mathematics', 'English']],
        ])->assertRedirect();

        $this->assertNull($this->teacherSubjects($ctx['teacher'], $ctx['class']));
    }

    public function test_null_assignment_remains_null(): void
    {
        $ctx = $this->seedSchoolWithTeacher();
        $this->assignTeacherSubjects($ctx['teacher'], $ctx['class'], null);

        $this->post('/settings/subjects', [
            'subjects' => ['4' => ['Mathematics']],
        ])->assertRedirect();

        $this->assertNull($this->teacherSubjects($ctx['teacher'], $ctx['class']));
    }

    public function test_pending_invite_filters_subjects_at_accept_time(): void
    {
        // Principal creates an invite that includes "Science", then later
        // removes "Science" from the catalog before the teacher accepts.
        // The accept handler must intersect against the *current* catalog
        // so the new teacher_classes row never references the stale name.
        $ctx = $this->seedSchoolWithTeacher();

        $token = Str::random(48);
        Invite::create([
            // Only the hash is stored; the plaintext lives in the link.
            'id' => Invite::tokenHash($token),
            'school_id' => $ctx['school']->id,
            'email' => 'newteacher@example.test',
            'name' => 'New Teacher',
            'role' => 'teacher',
            'expires_at' => now()->addHours((int) config('auth.invite_expiry_hours')),
            'assigned_classes' => json_encode([[
                'class_id' => $ctx['class']->id,
                'subjects' => ['Mathematics', 'Science'],
                'is_primary' => false,
            ]]),
        ]);

        // Principal removes "Science" while the invite is pending.
        $this->post('/settings/subjects', [
            'subjects' => ['4' => ['Mathematics', 'English']],
        ])->assertRedirect();

        // The /join route is gated by `guest` middleware, so we have to
        // shed the principal session cookie set by actingAsPrincipal()
        // before submitting the acceptance.
        $this->unencryptedCookies = [];
        $this->post("/join/{$token}", ['phone' => '0911000777', 'password' => 'hunter2hunter2'])
            ->assertRedirect();

        $newTeacher = User::where('email', 'newteacher@example.test')->firstOrFail();
        $row = DB::table('teacher_classes')
            ->where('teacher_id', $newTeacher->id)
            ->where('class_id', $ctx['class']->id)
            ->first();

        $this->assertNotNull($row, 'invite acceptance must create a teacher_classes row');
        $this->assertSame(['Mathematics'], json_decode((string) $row->subjects, true));
    }

    public function test_sweep_uses_per_grade_lists(): void
    {
        $ctx = $this->seedSchoolWithTeacher('4');

        // Add a grade-5 class and a teacher_classes row at grade 5.
        $class5 = SchoolClass::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'name' => '5A',
            'grade_level' => '5',
            'created_at' => now(),
        ]);
        $this->assignTeacherSubjects($ctx['teacher'], $ctx['class'], ['Mathematics', 'Science']);
        $this->assignTeacherSubjects($ctx['teacher'], $class5, ['Mathematics', 'Science']);

        // Remove "Science" from grade 4 only — grade-5 list keeps it.
        $this->post('/settings/subjects', [
            'subjects' => [
                '4' => ['Mathematics'],
                '5' => ['Mathematics', 'Science'],
            ],
        ])->assertRedirect();

        $this->assertSame(['Mathematics'], $this->teacherSubjects($ctx['teacher'], $ctx['class']));
        $this->assertSame(['Mathematics', 'Science'], $this->teacherSubjects($ctx['teacher'], $class5));
    }
}

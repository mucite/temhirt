<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\AdminAction;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Session as SessionRow;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the super-admin school deletion path
 * (DELETE /admin/schools/{id}). The destructive end of the operational
 * tools — irreversible, so the test focus is on guards (platform-admin
 * row, name-confirmation, reason required), the cascade (every tenant
 * row tied to school_id is gone), and the surviving audit trail.
 */
class AdminSchoolDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsSuperAdmin(): User
    {
        School::firstOrCreate(['id' => 'platform-admin'], [
            'name' => 'Temhirt Platform',
            'phone' => '0911000000',
            'license_number' => 'PLATFORM',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'school',
        ]);

        $admin = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => 'platform-admin',
            'name' => 'Platform Admin',
            'email' => 'admin@example.test',
            'phone' => '0911000999',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'super_admin',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_enabled_at' => now(),
            'created_at' => now(),
        ]);

        $sessionId = Str::random(64);
        SessionRow::create([
            'id' => $sessionId,
            'user_id' => $admin->id,
            'expires_at' => now()->addDays(30),
            'last_activity_at' => now(),
        ]);
        $this->withUnencryptedCookie(AuthSchool::SESSION_COOKIE, $sessionId);

        return $admin;
    }

    /**
     * Build a school populated across the cascade graph so the deletion
     * test is meaningful. We seed at least one row in every table that
     * has school_id (directly or transitively via student/user/class).
     */
    private function makePopulatedSchool(string $name = 'Bole Primary'): array
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'phone' => '0911000111',
            'license_number' => 'L-'.Str::random(4),
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'standard',
            'current_period_end' => now()->addDays(30),
        ]);

        $principal = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => 'Principal',
            'email' => 'p@'.Str::random(6).'.test',
            'phone' => '0911000222',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'principal',
            'phone_verified_at' => now(),
            'created_at' => now(),
        ]);

        $class = SchoolClass::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => '4A',
            'grade_level' => '4',
            'section' => 'A',
            'created_at' => now(),
        ]);

        $student = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'Test Student',
            'parent_name' => 'Test Parent',
            'parent_phone' => '0911000333',
            'created_at' => now(),
        ]);

        SmsMessage::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'recipient_phone' => '0911000333',
            'recipient_name' => 'Parent',
            'body' => 'Hello',
            'status' => 'sent',
            'type' => 'absent',
            'related_id' => $student->id,
            'created_at' => now(),
        ]);

        return compact('school', 'principal', 'class', 'student');
    }

    public function test_super_admin_can_delete_school_and_cascade_takes_all_tenant_rows(): void
    {
        $admin = $this->actingAsSuperAdmin();
        $ctx = $this->makePopulatedSchool();
        $schoolId = $ctx['school']->id;

        // Sanity: rows exist before deletion.
        $this->assertSame(1, User::where('school_id', $schoolId)->count());
        $this->assertSame(1, Student::where('school_id', $schoolId)->count());
        $this->assertSame(1, SchoolClass::where('school_id', $schoolId)->count());
        $this->assertSame(1, SmsMessage::where('school_id', $schoolId)->count());

        $this->delete('/admin/schools/'.$schoolId, [
            'reason' => 'Schools requested account deletion under data-erasure right.',
            'confirm_name' => 'Bole Primary',
        ])->assertRedirect(route('admin.schools'))->assertSessionHasNoErrors();

        // School row gone.
        $this->assertNull(School::find($schoolId));

        // Cascade: every school-scoped table is empty for this id.
        $this->assertSame(0, User::where('school_id', $schoolId)->count());
        $this->assertSame(0, Student::where('school_id', $schoolId)->count());
        $this->assertSame(0, SchoolClass::where('school_id', $schoolId)->count());
        $this->assertSame(0, SmsMessage::where('school_id', $schoolId)->count());

        // Audit row survives — scoped to platform-admin so the FK
        // cascade on admin_actions doesn't take it out.
        $audit = AdminAction::where('action', 'delete_school')->first();
        $this->assertNotNull($audit);
        $this->assertSame('platform-admin', $audit->school_id);
        $this->assertSame($admin->id, $audit->admin_id);
        $this->assertSame($schoolId, $audit->payload['deletedSchoolId'] ?? null);
        $this->assertSame('Bole Primary', $audit->payload['deletedSchoolName'] ?? null);
        $this->assertSame(1, $audit->payload['userCount'] ?? null);
        $this->assertSame(1, $audit->payload['studentCount'] ?? null);
        $this->assertSame('Schools requested account deletion under data-erasure right.', $audit->reason);
    }

    public function test_platform_admin_row_cannot_be_deleted(): void
    {
        $this->actingAsSuperAdmin();

        $this->delete('/admin/schools/platform-admin', [
            'reason' => 'attempting to delete the platform tenant',
            'confirm_name' => 'Temhirt Platform',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertNotNull(School::find('platform-admin'),
            'platform-admin row must survive any delete attempt');
        $this->assertSame(0, AdminAction::where('action', 'delete_school')->count(),
            'no audit row may be written for a refused delete');
    }

    public function test_wrong_confirm_name_aborts_before_any_db_write(): void
    {
        $this->actingAsSuperAdmin();
        $ctx = $this->makePopulatedSchool('Right Name');
        $schoolId = $ctx['school']->id;

        $this->delete('/admin/schools/'.$schoolId, [
            'reason' => 'this should not actually delete',
            'confirm_name' => 'Wrong Name',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertNotNull(School::find($schoolId));
        $this->assertSame(1, User::where('school_id', $schoolId)->count(),
            'cascade must not have run');
        $this->assertSame(0, AdminAction::where('action', 'delete_school')->count());
    }

    public function test_reason_is_required(): void
    {
        $this->actingAsSuperAdmin();
        $ctx = $this->makePopulatedSchool('A School');
        $schoolId = $ctx['school']->id;

        $this->delete('/admin/schools/'.$schoolId, [
            'confirm_name' => 'A School',
            // reason intentionally omitted
        ])->assertRedirect()->assertSessionHasErrors('reason');

        $this->assertNotNull(School::find($schoolId));
    }

    public function test_principal_cannot_delete_a_school(): void
    {
        $ctx = $this->actingAsPrincipal();
        $target = $this->makePopulatedSchool('Other School');

        $this->delete('/admin/schools/'.$target['school']->id, [
            'reason' => 'principal trying to delete a peer',
            'confirm_name' => 'Other School',
        ])->assertForbidden();

        $this->assertNotNull(School::find($target['school']->id));
        $this->assertSame(0, AdminAction::where('action', 'delete_school')->count());
    }

    public function test_delete_is_atomic_under_transaction(): void
    {
        // If the audit insert fails (e.g. during a future schema change),
        // the school must NOT be deleted — they roll back together. We
        // simulate by stubbing DB::transaction to throw mid-flight.
        $this->actingAsSuperAdmin();
        $ctx = $this->makePopulatedSchool('Atomic Test');
        $schoolId = $ctx['school']->id;

        DB::beginTransaction();
        try {
            // Manually force a failure path: drop the admin_actions table
            // for the duration of this assertion so the insert fails. We
            // wrap in our own outer transaction to roll the schema change
            // back at the end. (Not pretty, but it's the only way to test
            // atomicity short of stubbing the controller.)
            DB::statement('DROP TABLE admin_actions');

            $resp = $this->delete('/admin/schools/'.$schoolId, [
                'reason' => 'should fail atomically',
                'confirm_name' => 'Atomic Test',
            ]);

            // Either a 500 or a graceful redirect with error — the key
            // assertion is "school still exists" because the controller's
            // transaction rolled back when the audit insert failed.
            $this->assertNotNull(School::find($schoolId),
                'school must survive when the in-transaction audit insert fails');
        } finally {
            DB::rollBack();
        }
    }
}

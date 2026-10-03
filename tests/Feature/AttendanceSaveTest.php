<?php

namespace Tests\Feature;

use App\Jobs\SendPerRecipientSms;
use App\Models\Attendance;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceSaveTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeStudents(SchoolClass $class, int $n = 3): array
    {
        $students = [];
        for ($i = 0; $i < $n; $i++) {
            $students[] = Student::create([
                'id' => (string) Str::uuid(),
                'school_id' => $class->school_id,
                'class_id' => $class->id,
                'name' => "Kid {$i}",
                'parent_name' => "Parent {$i}",
                'parent_phone' => '091100020'.$i,
                'parent_language' => 'am',
                'is_active' => true,
                'created_at' => now(),
            ]);
        }

        return $students;
    }

    public function test_validation_errors_returned_for_missing_fields(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');
        $ctx = $this->actingAsPrincipal();

        $resp = $this->from('/attendance')->post('/attendance', []);

        $resp->assertSessionHasErrors(['class_id', 'date', 'records']);
    }

    public function test_save_writes_attendance_rows_and_dispatches_sms_for_absent(): void
    {
        Bus::fake();
        // Wednesday morning Addis (08:00) so the noon-cutoff doesn't fire.
        Carbon::setTestNow('2026-04-15 05:00:00');

        $ctx = $this->actingAsPrincipal([
            'school' => ['class_days' => json_encode([1, 2, 3, 4, 5])],
        ]);
        $students = $this->makeStudents($ctx['class'], 3);

        $records = [
            ['id' => $students[0]->id, 'status' => 'present'],
            ['id' => $students[1]->id, 'status' => 'absent'],
            ['id' => $students[2]->id, 'status' => 'absent'],
        ];

        $resp = $this->post('/attendance', [
            'class_id' => $ctx['class']->id,
            'date' => now()->toDateString(),
            // The form encodes records as a JSON string (see AttendanceSaveRequest::prepareForValidation).
            'records' => json_encode($records),
        ]);

        $resp->assertRedirect();   // back() — wherever they came from
        $resp->assertSessionHasNoErrors();

        $this->assertSame(3, Attendance::where('class_id', $ctx['class']->id)->count(),
            'three attendance rows must be written');
        $this->assertSame(2, Attendance::where('status', 'absent')->count());

        // The whole point of the queue overhaul: ONE job for N absent kids.
        Bus::assertDispatched(SendPerRecipientSms::class, 1);
        Bus::assertDispatched(SendPerRecipientSms::class, function (SendPerRecipientSms $job) {
            return count($job->studentIds) === 2;   // both absent
        });
    }

    public function test_resave_only_alerts_children_who_became_absent(): void
    {
        Bus::fake();
        Carbon::setTestNow('2026-04-15 05:00:00');

        $ctx = $this->actingAsPrincipal([
            'school' => ['class_days' => json_encode([1, 2, 3, 4, 5])],
        ]);
        $students = $this->makeStudents($ctx['class'], 3);
        $save = fn (array $statuses) => $this->post('/attendance', [
            'class_id' => $ctx['class']->id,
            'date' => now()->toDateString(),
            'records' => json_encode(array_map(
                fn ($s, $st) => ['id' => $s->id, 'status' => $st], $students, $statuses,
            )),
        ])->assertSessionHasNoErrors();

        // 08:00 — two absent: both parents alerted.
        $save(['present', 'absent', 'absent']);
        // 08:20 — one absentee arrives, another child is newly absent.
        // Only the newly absent child's parent may be texted; the parent
        // already told this morning must not get a second SMS.
        $save(['absent', 'present', 'absent']);
        // Re-saving the same sheet alerts nobody.
        $save(['absent', 'present', 'absent']);

        $dispatched = Bus::dispatched(SendPerRecipientSms::class)
            ->map(fn ($job) => collect($job->studentIds)->sort()->values()->all())->values()->all();
        $this->assertEquals([
            collect([$students[1]->id, $students[2]->id])->sort()->values()->all(),
            [$students[0]->id],
        ], $dispatched);
        $this->assertSame(2, Attendance::where('status', 'absent')->count());
    }

    public function test_save_blocked_before_school_day_starts(): void
    {
        Bus::fake();
        // 01:00 UTC = 04:00 Addis Ababa, before the 06:00 SMS window —
        // also before the school day. The save validator now refuses
        // pre-06:00 attempts so we never end up with the awkward
        // "saved at midnight, SMS goes out tomorrow morning" path. The
        // form UI also hides the submit button before 06:00; this is
        // the server backstop.
        Carbon::setTestNow('2026-04-15 01:00:00');

        $ctx = $this->actingAsPrincipal([
            'school' => ['class_days' => json_encode([1, 2, 3, 4, 5])],
        ]);
        $students = $this->makeStudents($ctx['class'], 2);

        $this->post('/attendance', [
            'class_id' => $ctx['class']->id,
            'date' => now()->toDateString(),
            'records' => json_encode([
                ['id' => $students[0]->id, 'status' => 'absent'],
                ['id' => $students[1]->id, 'status' => 'absent'],
            ]),
        ])->assertSessionHasErrors('date');

        // a refused save must not dispatch any SMS job
        Bus::assertNotDispatched(SendPerRecipientSms::class);
        $this->assertSame(0, Attendance::where('class_id', $ctx['class']->id)->count(),
            'no attendance rows must be written when the save is refused');
    }

    public function test_save_no_dispatch_when_everyone_present(): void
    {
        Bus::fake();
        Carbon::setTestNow('2026-04-15 05:00:00');
        $ctx = $this->actingAsPrincipal([
            'school' => ['class_days' => json_encode([1, 2, 3, 4, 5])],
        ]);
        $students = $this->makeStudents($ctx['class'], 2);

        $records = [
            ['id' => $students[0]->id, 'status' => 'present'],
            ['id' => $students[1]->id, 'status' => 'present'],
        ];

        $this->post('/attendance', [
            'class_id' => $ctx['class']->id,
            'date' => now()->toDateString(),
            'records' => json_encode($records),
        ])->assertSessionHasNoErrors();

        Bus::assertNotDispatched(SendPerRecipientSms::class);
    }

    public function test_cross_school_student_id_in_records_returns_403(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');
        $ctx = $this->actingAsPrincipal([
            'school' => ['class_days' => json_encode([1, 2, 3, 4, 5])],
        ]);

        // A student belonging to a DIFFERENT school. The form-level checks
        // would already have validated class_id ownership, but a crafted
        // POST could smuggle this id in. Backstop must abort 403.
        $otherSchool = School::create([
            'id' => (string) Str::uuid(), 'name' => 'Other', 'phone' => '0911999000',
            'license_number' => 'L', 'region' => 'Addis Ababa', 'city' => 'Addis',
            'kyc_status' => 'verified', 'plan' => 'trial', 'trial_ends_at' => now()->addDays(7),
        ]);
        $foreignStudent = TenantContext::runWithout(function () use ($otherSchool) {
            $foreignClass = SchoolClass::create([
                'id' => (string) Str::uuid(),
                'school_id' => $otherSchool->id,
                'name' => 'X',
                'grade_level' => '1',
                'section' => 'A',
                'created_at' => now(),
            ]);

            return Student::create([
                'id' => (string) Str::uuid(),
                'school_id' => $otherSchool->id,
                'class_id' => $foreignClass->id,
                'name' => 'Foreign Kid',
                'parent_name' => 'P',
                'parent_phone' => '0911000333',
                'parent_language' => 'am',
                'is_active' => true,
                'created_at' => now(),
            ]);
        });

        $records = [['id' => $foreignStudent->id, 'status' => 'absent']];
        $resp = $this->post('/attendance', [
            'class_id' => $ctx['class']->id,
            'date' => now()->toDateString(),
            'records' => json_encode($records),
        ]);

        $resp->assertForbidden();
        $this->assertSame(0, Attendance::count(), 'no rows must be written on the rejection path');
    }

    public function test_save_blocked_on_non_class_day(): void
    {
        Bus::fake();
        // 2026-04-19 is a Sunday; default class_days is Mon-Fri so this
        // should be refused as "not a class day" — the school doesn't
        // operate today.
        Carbon::setTestNow('2026-04-19 05:00:00');

        $ctx = $this->actingAsPrincipal();
        $students = $this->makeStudents($ctx['class'], 1);

        $resp = $this->from('/attendance')->post('/attendance', [
            'class_id' => $ctx['class']->id,
            'date' => now()->toDateString(),
            'records' => json_encode([['id' => $students[0]->id, 'status' => 'absent']]),
        ]);

        $resp->assertRedirect('/attendance');
        $resp->assertSessionHas('error');
        $this->assertSame(0, Attendance::count(), 'class-day gate must block the write');
        Bus::assertNotDispatched(SendPerRecipientSms::class);
    }
}

<?php

namespace Database\Seeders;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\EthiopianDate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Demo data — Bole Primary School + Hiwot (principal) + Selamawit
 * (head teacher) + Abebe (subject teacher) + Grade 4A + 8 students
 * with realistic Ethiopian names. Useful for local dev, QA, and
 * sales demos. **Never seeded in production.**
 *
 * Two layers of protection against ending up with fake students in
 * the live DB:
 *   1. DatabaseSeeder skips this class when APP_ENV=production.
 *   2. THIS class itself refuses to run if APP_ENV=production —
 *      defends against someone running `php artisan db:seed
 *      --class=DemoSeeder --force` directly and bypassing the
 *      DatabaseSeeder gate.
 *
 * Fully idempotent — uses updateOrCreate keyed by stable IDs so re-runs
 * don't multiply the data.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            // Belt-and-braces: even if a future ops mistake calls this
            // seeder directly on prod, the demo school + Hiwot + the
            // 8 fake parent phone numbers must never land. Refuse
            // loudly so the operator notices.
            $this->command?->warn('Refusing — DemoSeeder must not run in production. (DatabaseSeeder normally gates this; you called this class directly.)');

            return;
        }

        $schoolId = 'demo-school';
        $classId = 'demo-class';
        $userId = 'demo-user';                  // principal
        $headTeacherId = 'demo-head-teacher';   // homeroom teacher (is_primary=1)
        $teacherId = 'demo-teacher';            // subject teacher  (is_primary=0)

        School::updateOrCreate(['id' => $schoolId], [
            'name' => 'Bole Primary School',
            'phone' => '0911000111',
            'address' => 'Bole, Addis Ababa',
            'license_number' => 'AAEB-PRI-2024-DEMO',
            'region' => 'Addis Ababa',
            'city' => 'Bole',
            'school_type' => 'private',
            'kyc_status' => 'verified',
            'kyc_verified_at' => now(),
            'sms_sender' => 'BOLEPRIM',
            'plan' => 'trial',
            // Same trial window the signup flow uses, so a freshly seeded
            // demo school behaves identically to a real signup. Without
            // this the BillingGate sees trial_ends_at=null and the
            // dashboard's "trial ending soon" banner mis-fires showing
            // 0 days left on day one.
            'trial_ends_at' => now()->addDays((int) config('services.billing.trial_days', 14)),
        ]);

        User::updateOrCreate(['id' => $userId], [
            'school_id' => $schoolId,
            'name' => 'Hiwot Bogale',
            'email' => 'hiwot@boleprimary.et',
            'phone' => '0911000111',
            'password_hash' => Hash::make('changeme123'),
            'role' => 'principal',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
        ]);

        SchoolClass::updateOrCreate(['id' => $classId], [
            'school_id' => $schoolId,
            'name' => 'Grade 4A',
            'grade_level' => '4',
        ]);

        // Head (homeroom) teacher — owns the class. is_primary=1 means
        // she sees the daily attendance flow + class-wide announcements
        // for Grade 4A. Per the engaging-UX-as-teacher demo, sales calls
        // sign in as her to show the homeroom-teacher dashboard.
        User::updateOrCreate(['id' => $headTeacherId], [
            'school_id' => $schoolId,
            'name' => 'Selamawit Asefa',
            'email' => 'head@boleprimary.et',
            'phone' => '0911000222',
            'password_hash' => Hash::make('changeme123'),
            'role' => 'teacher',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
        ]);

        DB::table('teacher_classes')->updateOrInsert(
            ['teacher_id' => $headTeacherId, 'class_id' => $classId],
            ['is_primary' => 1, 'created_at' => now()],
        );

        // Subject teacher — same class but is_primary=0 + a constrained
        // subjects list. Demos the teacher-flavoured dashboard checklist
        // (Grades + Parent note only — homeroom-only items are correctly
        // hidden) and lets a sales call show the difference between
        // homeroom and subject-teacher views from real accounts rather
        // than the principal pretending to be either.
        User::updateOrCreate(['id' => $teacherId], [
            'school_id' => $schoolId,
            'name' => 'Abebe Bekele',
            'email' => 'teacher@boleprimary.et',
            'phone' => '0911000333',
            'password_hash' => Hash::make('changeme123'),
            'role' => 'teacher',
            'email_verified_at' => now(),
        ]);

        DB::table('teacher_classes')->updateOrInsert(
            ['teacher_id' => $teacherId, 'class_id' => $classId],
            ['is_primary' => 0, 'subjects' => json_encode(['Math', 'Science']), 'created_at' => now()],
        );

        // The fourth element flags a couple of students as having
        // overdue tuition so the principal-side reminder UI has
        // something to demo against.
        $students = [
            ['Liya Tadesse',    'Tadesse Bekele',  '0911234567', false],
            ['Nahom Girma',     'Girma Haile',     '0922345678', true],
            ['Sara Mekonnen',   'Mekonnen Alemu',  '0933456789', false],
            ['Yonas Tesfaye',   'Tesfaye Wolde',   '0944567890', true],
            ['Hana Bekele',     'Bekele Assefa',   '0955678901', false],
            ['Daniel Kebede',   'Kebede Mamo',     '0966789012', false],
            ['Ruth Alemu',      'Alemu Tadesse',   '0977890123', false],
            ['Abel Haile',      'Haile Gebre',     '0988901234', false],
        ];

        foreach ($students as [$name, $parent, $phone, $overdue]) {
            // Duplicate guard: same name + phone in this class = same kid.
            if (Student::where('class_id', $classId)
                ->where('name', $name)
                ->where('parent_phone', $phone)
                ->exists()) {
                continue;
            }

            $studentId = (string) Str::uuid();
            Student::create([
                'id' => $studentId,
                'school_id' => $schoolId,
                'class_id' => $classId,
                'name' => $name,
                'parent_name' => $parent,
                'parent_phone' => $phone,
                'parent_language' => 'am',
                'tuition_overdue' => $overdue,
                'is_active' => true,
            ]);

            // For the overdue students, also seed two unpaid periods
            // (last EC month + this EC month) so the period-aware UI
            // has something realistic to render in the demo. The
            // labels use Ethiopian Calendar months — same convention
            // as every other date surface in the app — so a sales
            // call shows what a real school would actually type.
            if ($overdue) {
                $now = now();
                $ecMonths = EthiopianDate::monthNames('en');
                [$ecY, $ecM] = EthiopianDate::nowEc();

                // Previous EC month with year wrap. EC has 13 months
                // (Meskerem=1 … Pagume=13); the % rather than naive
                // subtraction keeps the wrap correct on a Meskerem
                // seed run.
                $prevMonth = $ecM === 1 ? 13 : $ecM - 1;
                $prevYear = $ecM === 1 ? $ecY - 1 : $ecY;

                DB::table('tuition_periods')->insert([
                    [
                        'id' => (string) Str::uuid(),
                        'school_id' => $schoolId,
                        'student_id' => $studentId,
                        'period_label' => "{$ecMonths[$prevMonth]} {$prevYear}",
                        'note' => null,
                        'marked_at' => $now->copy()->subMonth()->startOfMonth(),
                        'cleared_at' => null,
                        'cleared_by' => null,
                        'created_at' => $now,
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'school_id' => $schoolId,
                        'student_id' => $studentId,
                        'period_label' => "{$ecMonths[$ecM]} {$ecY}",
                        'note' => null,
                        'marked_at' => $now->startOfMonth(),
                        'cleared_at' => null,
                        'cleared_by' => null,
                        'created_at' => $now,
                    ],
                ]);
            }
        }

        $this->command?->info('Demo principal:    hiwot@boleprimary.et / changeme123');
        $this->command?->info('Demo head teacher: head@boleprimary.et / changeme123 (homeroom of Grade 4A)');
        $this->command?->info('Demo teacher:      teacher@boleprimary.et / changeme123 (Math + Science only)');
    }
}

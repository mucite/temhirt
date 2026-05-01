<?php

namespace Database\Seeders;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Demo data — Bole Primary School + Hiwot (principal) + Grade 4A class +
 * eight students with realistic Ethiopian names. Useful for local dev,
 * QA, and demos. **Never seeded in production** (DatabaseSeeder gates
 * the call).
 *
 * Fully idempotent — uses updateOrCreate keyed by stable IDs so re-runs
 * don't multiply the data.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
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

            Student::create([
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'class_id' => $classId,
                'name' => $name,
                'parent_name' => $parent,
                'parent_phone' => $phone,
                'parent_language' => 'am',
                'tuition_overdue' => $overdue,
                'is_active' => true,
            ]);
        }

        $this->seedBdSandbox();

        $this->command?->info('Demo principal:    hiwot@boleprimary.et / changeme123');
        $this->command?->info('Demo head teacher: head@boleprimary.et / changeme123 (homeroom of Grade 4A)');
        $this->command?->info('Demo teacher:      teacher@boleprimary.et / changeme123 (Math + Science only)');
        $this->command?->info('BD sandbox:        bd@easymaz.et / changeme123 (own school, full principal access — play freely)');
    }

    /**
     * Internal sandbox school for the business-development hire to learn
     * the product against. Separate from the canonical Bole Primary
     * demo so prospect-facing demos and her own experiments don't
     * clobber each other — she can break it, reset it, send 300 SMS to
     * her own phone, and Hiwot's account stays clean for the next
     * sales call. Seeded as plan='trial' with the standard 14-day
     * window so the buyer-journey banners (trial-ending-soon, etc.)
     * fire on the same schedule a real signup sees.
     */
    private function seedBdSandbox(): void
    {
        $schoolId = 'bd-sandbox';
        $userId = 'bd-sandbox-user';
        $classId = 'bd-sandbox-class';

        School::updateOrCreate(['id' => $schoolId], [
            'name' => 'Easymaz Sandbox',
            'phone' => '0911000444',
            'address' => 'Internal',
            'license_number' => 'EMZ-SANDBOX',
            'region' => 'Addis Ababa',
            'city' => 'Addis Ababa',
            'school_type' => 'private',
            'kyc_status' => 'verified',
            'kyc_verified_at' => now(),
            // No custom sender ID — the sandbox falls through to the
            // platform default, which is the most realistic experience
            // a fresh school sees on day one.
            'sms_sender' => 'SCHOOL',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays((int) config('services.billing.trial_days', 14)),
        ]);

        User::updateOrCreate(['id' => $userId], [
            'school_id' => $schoolId,
            'name' => 'BD Sandbox',
            'email' => 'bd@easymaz.et',
            'phone' => '0911000444',
            'password_hash' => Hash::make('changeme123'),
            'role' => 'principal',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
        ]);

        // One starter class so the BD hire's first action ("how do I
        // mark attendance?") doesn't trip on the no-class empty state
        // — she sees the real flow immediately. She can make more.
        SchoolClass::updateOrCreate(['id' => $classId], [
            'school_id' => $schoolId,
            'name' => 'Sample Class',
            'grade_level' => '5',
        ]);

        DB::table('teacher_classes')->updateOrInsert(
            ['teacher_id' => $userId, 'class_id' => $classId],
            ['is_primary' => 1, 'created_at' => now()],
        );
    }
}

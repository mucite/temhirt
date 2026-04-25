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
        $classId  = 'demo-class';
        $userId   = 'demo-user';

        School::updateOrCreate(['id' => $schoolId], [
            'name'            => 'Bole Primary School',
            'phone'           => '0911000111',
            'address'         => 'Bole, Addis Ababa',
            'license_number'  => 'AAEB-PRI-2024-DEMO',
            'region'          => 'Addis Ababa',
            'city'            => 'Bole',
            'school_type'     => 'private',
            'kyc_status'      => 'verified',
            'kyc_verified_at' => now(),
            'sms_sender'      => 'BOLEPRIM',
            'plan'            => 'trial',
        ]);

        User::updateOrCreate(['id' => $userId], [
            'school_id'         => $schoolId,
            'name'              => 'Hiwot Bogale',
            'email'             => 'hiwot@boleprimary.et',
            'phone'             => '0911000111',
            'password_hash'     => Hash::make('changeme123'),
            'role'              => 'principal',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
        ]);

        SchoolClass::updateOrCreate(['id' => $classId], [
            'school_id'  => $schoolId,
            'name'       => 'Grade 4A',
            'grade_level'=> '4',
        ]);

        DB::table('teacher_classes')->updateOrInsert(
            ['teacher_id' => $userId, 'class_id' => $classId],
            ['is_primary' => 1, 'created_at' => now()],
        );

        $students = [
            ['Liya Tadesse',    'Tadesse Bekele',  '0911234567', 'paid'  ],
            ['Nahom Girma',     'Girma Haile',     '0922345678', 'unpaid'],
            ['Sara Mekonnen',   'Mekonnen Alemu',  '0933456789', 'paid'  ],
            ['Yonas Tesfaye',   'Tesfaye Wolde',   '0944567890', 'unpaid'],
            ['Hana Bekele',     'Bekele Assefa',   '0955678901', 'paid'  ],
            ['Daniel Kebede',   'Kebede Mamo',     '0966789012', 'paid'  ],
            ['Ruth Alemu',      'Alemu Tadesse',   '0977890123', 'paid'  ],
            ['Abel Haile',      'Haile Gebre',     '0988901234', 'unpaid'],
        ];

        foreach ($students as [$name, $parent, $phone, $fee]) {
            // Duplicate guard: same name + phone in this class = same kid.
            if (Student::where('class_id', $classId)
                ->where('name', $name)
                ->where('parent_phone', $phone)
                ->exists()) continue;

            Student::create([
                'id'              => (string) Str::uuid(),
                'school_id'       => $schoolId,
                'class_id'        => $classId,
                'name'            => $name,
                'parent_name'     => $parent,
                'parent_phone'    => $phone,
                'parent_language' => 'am',
                'fee_status'      => $fee,
                'is_active'       => true,
            ]);
        }

        $this->command?->info('Demo school login: hiwot@boleprimary.et / changeme123');
    }
}

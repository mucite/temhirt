<?php

namespace Tests;

use App\Http\Middleware\AuthSchool;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Session as SessionRow;
use App\Models\User;
use App\Services\BillingGate;
use App\Services\Sms\SmsGateway;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Replace the real SMS gateway with an in-memory fake for every
        // test. Real Http calls would either timeout or hit AfroMessage's
        // production endpoint; both are unacceptable for a test suite.
        // Individual tests can pull this back out via $this->app->make()
        // to inspect what was sent.
        $this->app->instance(SmsGateway::class, new FakeSmsGateway);

        // BillingGate caches school+counters in a static array on the
        // class. That cache leaks across tests inside a worker process,
        // making test order matter. Drop it before each test.
        BillingGate::flush();

        // TenantContext is also a static singleton — set during a
        // previous test by AuthSchool middleware, it would refuse INSERT
        // of new schools in this test ("cross-tenant write blocked").
        // Clear it so each test starts neutral; helpers that exercise
        // tenant-scoped flows can call AuthSchool middleware to set it.
        TenantContext::clear();

        // Swap @vite for a no-op so tests don't choke on a missing
        // public/build/manifest.json. CI doesn't run `npm run build`
        // (no JS/CSS testing happens here), and assertForbidden /
        // assertOk on a route that renders an error page would
        // otherwise fail with "Vite manifest not found" instead of the
        // real assertion the test cares about. Production still uses
        // the real Vite via deploy.sh:91 (`npm install && npm run build`).
        $this->withoutVite();
    }

    /**
     * Spin up a school + principal + (optionally) a class, then create
     * a sessions row + cookie so a feature test can hit auth-protected
     * routes without going through OTP / login forms.
     *
     * @return array{school:School, user:User, class:?SchoolClass, sessionId:string}
     */
    protected function actingAsPrincipal(array $overrides = []): array
    {
        return $this->actingAsRole('principal', $overrides);
    }

    /** @return array{school:School, user:User, class:?SchoolClass, sessionId:string} */
    protected function actingAsTeacher(array $overrides = []): array
    {
        return $this->actingAsRole('teacher', $overrides);
    }

    /** @return array{school:School, user:User, class:?SchoolClass, sessionId:string} */
    private function actingAsRole(string $role, array $overrides = []): array
    {
        $school = School::create(array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'Test School',
            'phone' => '0911000111',
            'license_number' => 'L-1',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14),
            // SmsService refuses every send when no sender is allocated
            // (sms.error.senderNotAllocated). Default-allocate a real
            // value so tests don't have to set this on every school.
            // Pass `'sms_sender' => null` via the `school` override to
            // exercise the unallocated path explicitly.
            'sms_sender' => 'TEMHIRT',
        ], $overrides['school'] ?? []));

        $user = User::create(array_merge([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => $role === 'principal' ? 'Test Principal' : 'Test Teacher',
            'email' => $role.'@example.test',
            'phone' => $role === 'principal' ? '0911000222' : '0911000333',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => $role,
            // Mark phone-verified so the verify-phone middleware doesn't
            // bounce auth-protected requests during the test.
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
            'created_at' => now(),
        ], $overrides['user'] ?? []));

        $class = null;
        if (! empty($overrides['createClass'] ?? true)) {
            $class = SchoolClass::create(array_merge([
                'id' => (string) Str::uuid(),
                'school_id' => $school->id,
                'name' => '4A',
                'grade_level' => '4',
                'section' => 'A',
                'created_at' => now(),
            ], $overrides['class'] ?? []));

            // Teachers need a teacher_classes row to access the class.
            if ($role === 'teacher') {
                DB::table('teacher_classes')->insert([
                    'teacher_id' => $user->id,
                    'class_id' => $class->id,
                    'is_primary' => 1,
                    'subjects' => null,
                    'created_at' => now(),
                ]);
            }
        }

        $sessionId = Str::random(64);
        SessionRow::create([
            'id' => $sessionId,
            'user_id' => $user->id,
            'expires_at' => now()->addDays(30),
            'last_activity_at' => now(),
        ]);

        // The session cookie is what AuthSchool reads. The app exempts
        // tmh_session from EncryptCookies (see AppServiceProvider) so we
        // pass it as an unencrypted cookie — withCookie() would route
        // through the encrypted-cookie path and decrypt to null in the
        // middleware, leaving the request unauthenticated.
        $this->withUnencryptedCookie(AuthSchool::SESSION_COOKIE, $sessionId);

        return compact('school', 'user', 'class', 'sessionId');
    }
}

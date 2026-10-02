<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Sms\SmsGateway;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\FakeSmsGateway;
use Tests\TestCase;

/**
 * `php artisan school:verify <id>` must tell the principal they're
 * approved, the same as the admin Verify button — otherwise a school
 * verified from the terminal never learns it can subscribe.
 */
class SchoolVerifyCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pendingSchool(bool $withPrincipal = true): School
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Bole Primary',
            'phone' => '0911000111',
            'license_number' => 'L-VERIFY',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'pending',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);

        if ($withPrincipal) {
            User::create([
                'id' => (string) Str::uuid(),
                'school_id' => $school->id,
                'name' => 'Abebe Kebede',
                'email' => 'abebe@example.test',
                'phone' => '0933169421',
                'password_hash' => Hash::make('hunter2hunter2'),
                'role' => 'principal',
                'phone_verified_at' => now(),
            ]);
        }

        return $school;
    }

    public function test_verify_texts_the_principal_inside_the_send_window(): void
    {
        // Wednesday 10:00 Addis = 07:00 UTC, inside 06:00–21:00.
        Carbon::setTestNow(Carbon::parse('2026-09-30 07:00:00', 'UTC'));
        $school = $this->pendingSchool();

        $this->artisan('school:verify', ['id' => $school->id])
            ->expectsOutput('Verification SMS sent to the principal.')
            ->assertSuccessful();

        $this->assertSame('verified', $school->fresh()->kyc_status);

        $gateway = $this->app->make(SmsGateway::class);
        $this->assertInstanceOf(FakeSmsGateway::class, $gateway);
        $this->assertCount(1, $gateway->calls);
        $this->assertSame('0933169421', $gateway->calls[0]['payload']['to']);

        $row = SmsMessage::where('school_id', $school->id)->sole();
        $this->assertSame('custom', $row->type);
        $this->assertSame($school->id, $row->related_id);
        $this->assertSame('sent', $row->status);
    }

    public function test_verify_at_night_queues_the_text_for_the_morning(): void
    {
        // Saturday 01:50 Addis = Friday 22:50 UTC, outside the window.
        Carbon::setTestNow(Carbon::parse('2026-10-02 22:50:00', 'UTC'));
        $school = $this->pendingSchool();

        $this->artisan('school:verify', ['id' => $school->id])
            ->expectsOutput('Verification SMS queued for the next send window.')
            ->assertSuccessful();

        $this->assertSame('scheduled', SmsMessage::where('school_id', $school->id)->sole()->status);
    }

    public function test_verify_warns_when_there_is_no_principal_to_text(): void
    {
        $school = $this->pendingSchool(withPrincipal: false);

        $this->artisan('school:verify', ['id' => $school->id])
            ->expectsOutput('Verified: Bole Primary')
            ->expectsOutput('No principal phone on file — verification SMS not sent.')
            ->assertSuccessful();

        $this->assertSame('verified', $school->fresh()->kyc_status);
    }
}

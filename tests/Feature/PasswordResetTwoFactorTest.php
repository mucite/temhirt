<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\PasswordResetToken;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An SMS reset code proves the phone, not the authenticator. A user with
 * TOTP enrolled must still pass the second factor after resetting, or a
 * SIM swap is enough to take over a super-admin account.
 */
class PasswordResetTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private function adminWithResetCode(bool $totp): User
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
        $user = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => 'platform-admin',
            'name' => 'Founder',
            'email' => 'founder@example.test',
            'phone' => '0911000999',
            'password_hash' => Hash::make('old-password-123'),
            'role' => 'super_admin',
            'phone_verified_at' => now(),
            'totp_secret' => $totp ? 'JBSWY3DPEHPK3PXP' : null,
            'totp_enabled_at' => $totp ? now() : null,
        ]);
        PasswordResetToken::create([
            'id' => PasswordResetToken::codeHash('ABCDEFGH'),
            'user_id' => $user->id,
            'expires_at' => now()->addMinutes(30),
        ]);

        return $user;
    }

    private function reset()
    {
        return $this->post('/reset-password', [
            'email' => 'founder@example.test',
            'code' => 'abcdefgh',
            'new_password' => 'New-password-456!',
            'new_password_confirmation' => 'New-password-456!',
        ]);
    }

    public function test_reset_with_totp_goes_to_the_two_factor_challenge_without_a_session(): void
    {
        $user = $this->adminWithResetCode(totp: true);

        $this->reset()->assertRedirect(route('two-factor.challenge'))
            ->assertCookieMissing(AuthSchool::SESSION_COOKIE);

        $this->assertSame(0, SessionRow::where('user_id', $user->id)->count());
        $this->assertTrue(Hash::check('New-password-456!', $user->fresh()->password_hash));
    }

    public function test_reset_without_totp_still_signs_in(): void
    {
        $user = $this->adminWithResetCode(totp: false);

        $this->reset()->assertRedirect();

        $this->assertSame(1, SessionRow::where('user_id', $user->id)->count());
    }
}

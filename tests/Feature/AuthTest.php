<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function makeSchoolAndUser(array $userOverrides = []): array
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Bole Primary',
            'phone' => '0911000111',
            'license_number' => 'L-1',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14),
        ]);

        $user = User::create(array_merge([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => 'Hiwot',
            'email' => 'hiwot@example.test',
            'phone' => '0911000222',
            'password_hash' => Hash::make('correct-horse-battery'),
            'role' => 'principal',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
            'created_at' => now(),
        ], $userOverrides));

        return [$school, $user];
    }

    public function test_login_with_valid_credentials_creates_session_and_redirects(): void
    {
        [$school, $user] = $this->makeSchoolAndUser();

        $response = $this->post('/login', [
            'email' => 'hiwot@example.test',
            'password' => 'correct-horse-battery',
        ]);

        $response->assertRedirect('/dashboard');

        $this->assertSame(1, SessionRow::where('user_id', $user->id)->count(),
            'a session row must be created on successful login');
        $response->assertCookie(AuthSchool::SESSION_COOKIE);
    }

    public function test_login_with_wrong_password_returns_back_with_error(): void
    {
        [$school, $user] = $this->makeSchoolAndUser();

        $response = $this->from('/login')->post('/login', [
            'email' => 'hiwot@example.test',
            'password' => 'wrong',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHas('error');
        $this->assertSame(0, SessionRow::where('user_id', $user->id)->count(),
            'no session row on failed login — credential leak via session table prevention');
    }

    public function test_login_with_unknown_email_returns_back_with_error(): void
    {
        $response = $this->from('/login')->post('/login', [
            'email' => 'never@signed.up',
            'password' => 'whatever',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHas('error');
    }

    public function test_login_with_invalid_email_format_returns_validation_error(): void
    {
        $response = $this->from('/login')->post('/login', [
            'email' => 'not-an-email',
            'password' => 'whatever',
        ]);

        $response->assertSessionHasErrors(['email']);
    }

    public function test_deactivated_user_cannot_log_in(): void
    {
        [$school, $user] = $this->makeSchoolAndUser([
            'deactivated_at' => now()->subDay(),
        ]);

        $response = $this->from('/login')->post('/login', [
            'email' => 'hiwot@example.test',
            'password' => 'correct-horse-battery',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHas('error');
        $this->assertSame(0, SessionRow::where('user_id', $user->id)->count());
    }

    public function test_logout_destroys_session_row_and_redirects(): void
    {
        $ctx = $this->actingAsPrincipal();
        $userId = $ctx['user']->id;

        $response = $this->post('/logout');

        $response->assertRedirect('/login');
        $this->assertSame(0, SessionRow::where('user_id', $userId)->count(),
            'logout must delete the session row, not just expire the cookie');
    }

    /**
     * Open-redirect regression. /login accepts a `?next=` hint so a deep
     * link survives the auth detour, but the input must be sanitised
     * before redirect() consumes it. A protocol-relative or absolute URL
     * lets an attacker phish via a temhirt.com link that bounces the user
     * to evil.com after a successful login. AuthController::sanitizeRedirectPath
     * is the chokepoint.
     */
    #[DataProvider('hostileRedirectInputs')]
    public function test_login_refuses_hostile_next_targets(string $hostileNext): void
    {
        [$school, $user] = $this->makeSchoolAndUser();

        $response = $this->post('/login', [
            'email' => 'hiwot@example.test',
            'password' => 'correct-horse-battery',
            'next' => $hostileNext,
        ]);

        $response->assertRedirect('/dashboard');
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function hostileRedirectInputs(): array
    {
        return [
            'protocol-relative' => ['//evil.com/phish'],
            'absolute https' => ['https://evil.com/phish'],
            'absolute http' => ['http://evil.com/phish'],
            'backslash escape' => ['/\\evil.com'],
            'double backslash' => ['\\\\evil.com'],
            'data URI' => ['data:text/html,<script>'],
            'javascript URI' => ['javascript:alert(1)'],
            'empty' => [''],
        ];
    }

    public function test_login_keeps_safe_relative_next_target(): void
    {
        [$school, $user] = $this->makeSchoolAndUser();

        $response = $this->post('/login', [
            'email' => 'hiwot@example.test',
            'password' => 'correct-horse-battery',
            'next' => '/settings/billing',
        ]);

        $response->assertRedirect('/settings/billing');
    }
}

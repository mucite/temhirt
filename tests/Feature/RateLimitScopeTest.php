<?php

namespace Tests\Feature;

use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * A limit belongs to the person and the action, not to the building's internet connection.
 *
 * Plain throttle:N,M keyed every limit by IP and shared one counter across routes, so a school on
 * one router — or anyone behind a carrier's shared address — hit 429 for things they never did.
 */
class RateLimitScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('verify-send');
    }

    public function test_two_people_on_one_connection_do_not_share_a_limit(): void
    {
        // Principal A uses up their three verification sends…
        $this->actingAsPrincipal(['user' => ['phone_verified_at' => null]]);
        for ($i = 0; $i < 3; $i++) {
            $this->post('/verify-phone/send')->assertStatus(302);
        }
        $this->post('/verify-phone/send')->assertStatus(429);

        // …and principal B, at another school but on the same IP, still has theirs.
        // Built outside the first request's tenant context, which would otherwise refuse a second school.
        TenantContext::runWithout(fn () => $this->actingAsPrincipal([
            'user' => ['phone_verified_at' => null, 'email' => 'second@example.test', 'phone' => '0911000555'],
            'createClass' => false,
        ]));
        $this->post('/verify-phone/send')->assertStatus(302);
    }

    public function test_one_action_does_not_use_up_another(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->post('/forgot-password', ['email' => 'someone@example.test'])->assertStatus(302);
        }
        $this->post('/forgot-password', ['email' => 'someone@example.test'])->assertStatus(429);

        // Signing up from the same address is a different action, so it is not blocked.
        $this->post('/signup', [])->assertStatus(302);
        // Nor is a reset request for a different account.
        $this->post('/forgot-password', ['email' => 'other@example.test'])->assertStatus(302);
    }

    public function test_guessing_a_reset_code_is_bounded_per_account_across_addresses(): void
    {
        $attempt = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/reset-password', [
                'email' => 'target@example.test', 'code' => 'WRONG234',
                'new_password' => 'a-new-password-2026', 'new_password_confirmation' => 'a-new-password-2026',
            ]);

        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4', '10.0.0.5'] as $ip) {
            $attempt($ip)->assertStatus(302);
        }
        $attempt('10.0.0.6')->assertStatus(429);
    }
}

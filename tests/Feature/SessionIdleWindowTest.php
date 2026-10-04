<?php

namespace Tests\Feature;

use App\Models\Session as SessionRow;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Closing the browser for a few hours does not sign school staff out.
 *
 * The idle window was 60 minutes, so a principal who closed the browser over lunch came back to the
 * login page with a cookie that was good for another month. School staff now have days; platform
 * staff, who can see every school, a day.
 */
class SessionIdleWindowTest extends TestCase
{
    use RefreshDatabase;

    private function lastActive(string $sessionId, \DateTimeInterface $at): void
    {
        TenantContext::runWithout(fn () => SessionRow::where('id', $sessionId)->update(['last_activity_at' => $at]));
    }

    public function test_a_principal_back_after_a_night_away_is_still_signed_in(): void
    {
        $ctx = $this->actingAsPrincipal();
        $this->lastActive($ctx['sessionId'], now()->subHours(14));

        $this->get('/dashboard')->assertOk();
    }

    public function test_a_principal_away_for_more_than_a_week_signs_in_again(): void
    {
        $ctx = $this->actingAsPrincipal();
        $this->lastActive($ctx['sessionId'], now()->subDays(8));

        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_the_window_is_configurable(): void
    {
        config(['auth.idle_minutes' => 60]);
        $ctx = $this->actingAsPrincipal();
        $this->lastActive($ctx['sessionId'], now()->subHours(2));

        $this->get('/dashboard')->assertRedirect(route('login'));
    }
}

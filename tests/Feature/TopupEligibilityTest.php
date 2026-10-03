<?php

namespace Tests\Feature;

use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Top-up credit only works while a paid plan runs. An expired school must
 * not be sent to Chapa to pay for credit it can't use.
 */
class TopupEligibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_expired_school_cannot_start_a_topup_checkout(): void
    {
        $ctx = $this->actingAsPrincipal([
            'school' => [
                'plan' => 'school',
                'kyc_status' => 'verified',
                'trial_ends_at' => null,
                'current_period_end' => now()->subDays(5),
            ],
        ]);

        $this->from('/settings/billing')
            ->post('/settings/billing/topup')
            ->assertRedirect('/settings/billing')
            ->assertSessionHas('error', __('bill.topup.needsActivePlan'));

        $this->assertSame(0, Subscription::where('school_id', $ctx['school']->id)->count());
    }
}

<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Services\ChapaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression coverage for the production payment-activation path.
 *
 * The school's plan column and the Subscription row's paid_at must
 * always agree. If activate() ever ships a partial update (e.g.,
 * marks Subscription paid but forgets to flip schools.plan), the
 * dashboard will show "Free trial" alongside a paid invoice — a
 * billing-confidence-destroying experience that just hit the demo
 * data and prompted this test.
 *
 * Pin the invariant here so any future refactor of activate() has to
 * keep both fields in lockstep.
 */
class ChapaActivateTest extends TestCase
{
    use RefreshDatabase;

    public function test_activate_keeps_school_plan_in_sync_with_subscription(): void
    {
        $ctx = $this->actingAsPrincipal([
            'school' => ['plan' => 'trial', 'trial_ends_at' => now()->addDays(7)],
        ]);

        $sub = Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'pending',
            'created_at' => now(),
        ]);

        $result = app(ChapaService::class)->activate($sub->id, 'chapa-ref-123');

        $this->assertTrue($result['ok'], 'activate() should succeed');
        $this->assertFalse($result['alreadyApplied']);

        $sub->refresh();
        $school = $ctx['school']->fresh();

        $this->assertSame('paid', $sub->status);
        $this->assertNotNull($sub->paid_at);
        $this->assertNotNull($sub->period_end);

        // The two columns the principal billing page reads from. They
        // must agree with the Subscription that was just paid, otherwise
        // the dashboard will lie about the school's state.
        $this->assertSame('school', $school->plan, 'schools.plan must match the activated Subscription.plan');
        $this->assertNotNull($school->current_period_end, 'schools.current_period_end must be set after activate()');
        $this->assertSame(
            $sub->period_end->toDateTimeString(),
            $school->current_period_end->toDateTimeString(),
            'schools.current_period_end must match the activated Subscription.period_end exactly'
        );
    }

    public function test_activate_is_idempotent(): void
    {
        $ctx = $this->actingAsPrincipal([
            'school' => ['plan' => 'school', 'current_period_end' => now()->addMonths(2)],
        ]);

        // Already-paid sub — webhook retry case. activate() should detect
        // the prior paid state and short-circuit, NOT extend the period.
        $sub = Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'paid',
            'paid_at' => now()->subDay(),
            'period_end' => now()->addMonths(2),
            'created_at' => now()->subDay(),
        ]);

        $periodBefore = $ctx['school']->fresh()->current_period_end;

        $result = app(ChapaService::class)->activate($sub->id, 'chapa-ref-retry');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['alreadyApplied'], 'second activate() must short-circuit, not double-extend');
        $this->assertEquals(
            $periodBefore?->toDateTimeString(),
            $ctx['school']->fresh()->current_period_end?->toDateTimeString(),
            'webhook retry must not push current_period_end forward'
        );
    }
}

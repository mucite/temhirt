<?php

namespace Tests\Feature;

use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression coverage for the principal billing page (/settings/billing).
 *
 * Subscription copy is high-stakes — a bad word can make a free-trial
 * school think they're being auto-charged, or make a paid school think
 * their plan is one-shot. Pin the user-facing strings so view-level
 * changes have to acknowledge the contract.
 */
class BillingPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_trial_school_sees_trial_ends_copy_not_renews(): void
    {
        // The app defaults to am during request handling (APP_LOCALE) and
        // the SetLocale middleware re-resolves on every request, so test
        // assertions ride the AM rendering. Pick prefix-disjoint substrings:
        //   bill.trialEndsOn = "ሙከራዎ :date ያበቃል"   (unique: "ሙከራዎ")
        //   bill.renewsOn    = "በ:date ይታደሳል"      (unique: "ይታደሳል")
        // The badge uses bare "ሙከራ" without -ዎ, so "ሙከራዎ" is
        // exclusive to the trial-ends sentence.
        $this->actingAsPrincipal([
            'school' => ['plan' => 'trial', 'trial_ends_at' => now()->addDays(7)],
        ]);

        $this->get('/settings/billing')
            ->assertOk()
            ->assertSee('ሙከራዎ')
            ->assertSee('ያበቃል')
            ->assertDontSee('ይታደሳል');
    }

    public function test_paid_school_sees_renews_copy_not_trial_ends(): void
    {
        $ctx = $this->actingAsPrincipal([
            'school' => [
                'plan' => 'school',
                'trial_ends_at' => now()->subDays(30),
                'current_period_end' => now()->addMonths(2),
            ],
        ]);

        // Paid Subscription row so BillingGate computes paid_active.
        Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'paid',
            'paid_at' => now()->subDays(30),
            'period_end' => now()->addMonths(2),
            'created_at' => now()->subDays(30),
        ]);

        $this->get('/settings/billing')
            ->assertOk()
            ->assertSee('ይታደሳል')
            ->assertDontSee('ሙከራዎ');
    }

    public function test_billing_page_blocks_teachers(): void
    {
        $this->actingAsTeacher();

        $this->get('/settings/billing')->assertForbidden();
    }
}

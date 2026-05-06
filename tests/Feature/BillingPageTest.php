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

    public function test_sandbox_school_shows_one_banner_and_marks_paid_row_in_history(): void
    {
        // Bug this guards: a school in sandbox mode pays via Chapa test
        // cards → ChapaService::activate() correctly skips entitlement
        // (security guard, see ChapaService.php:242-263). Without this
        // coverage the principal saw "Paid 11,800" in history alongside
        // "Trial · X days left" in the status card with nothing tying
        // the two together. Now: one sandbox banner + a per-row badge
        // on the matching history line.
        $ctx = $this->actingAsPrincipal([
            'school' => [
                'plan' => 'trial',
                'chapa_sandbox' => true,
                'trial_ends_at' => now()->addDays(12),
            ],
        ]);

        Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'paid',
            'is_sandbox' => true,
            'paid_at' => now()->subMinutes(30),
            'period_end' => null, // sandbox activate() never sets this
            'created_at' => now()->subMinutes(30),
        ]);

        $response = $this->get('/settings/billing')->assertOk();

        // Single banner — the user-visible bug was two stacked warnings
        // saying overlapping things. The body of the banner appears
        // exactly once on the page.
        $banner = __('bill.sandbox.banner');
        $this->assertSame(1, substr_count($response->getContent(), $banner),
            'sandbox warning must render as one banner, not duplicated');

        // History row marks the sandbox sub so the principal can identify
        // which paid line was the test transaction.
        $response->assertSee(__('bill.history.sandboxPaid'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Services\ChapaService;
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

    public function test_sandbox_school_shows_only_sandbox_history_with_receipt(): void
    {
        // Mode-isolated UI rule: a school in sandbox mode sees the demo
        // reality end-to-end (banner + sandbox sub + sandbox receipt link).
        // Live subs (if any from a prior live period) are HIDDEN so the
        // two realities don't bleed into one another. The test receipt
        // link is part of the demo so sales can walk a principal through
        // the full post-payment flow.
        $ctx = $this->actingAsPrincipal([
            'school' => [
                'plan' => 'trial',
                'chapa_sandbox' => true,
                'trial_ends_at' => now()->addDays(12),
            ],
        ]);

        $sandboxRef = 'TEST-APQ1kcaiCZi2';
        Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'paid',
            'is_sandbox' => true,
            'provider_ref' => $sandboxRef,
            'paid_at' => now()->subMinutes(30),
            'created_at' => now()->subMinutes(30),
        ]);

        // A stray live sub from a prior live period — must NOT appear
        // while the school is in sandbox mode.
        $liveRef = 'LIVE-prior-period';
        Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'paid',
            'is_sandbox' => false,
            'provider_ref' => $liveRef,
            'paid_at' => now()->subMonths(2),
            'created_at' => now()->subMonths(2),
        ]);

        $response = $this->get('/settings/billing')->assertOk();

        // Single sandbox banner up top.
        $this->assertSame(1, substr_count($response->getContent(), __('bill.sandbox.banner')));

        // Sandbox row's receipt link is rendered.
        $response->assertSee(__('bill.history.viewReceipt'))
            ->assertSee(ChapaService::receiptUrlFor($sandboxRef), false);

        // Live row from the prior period is hidden — no leakage.
        $response->assertDontSee(ChapaService::receiptUrlFor($liveRef), false);
    }

    public function test_live_school_hides_any_lingering_sandbox_subs(): void
    {
        // Reverse direction: school is now live (chapa_sandbox=false).
        // Old sandbox demo rows from a previous sales call must NOT show
        // up — the principal's history is exclusively their real money.
        $ctx = $this->actingAsPrincipal([
            'school' => [
                'plan' => 'school',
                'chapa_sandbox' => false,
                'current_period_end' => now()->addMonths(2),
            ],
        ]);

        $liveRef = 'APQ1kcaiCZi2';
        Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'paid',
            'is_sandbox' => false,
            'provider_ref' => $liveRef,
            'paid_at' => now()->subDays(1),
            'period_end' => now()->addMonths(2),
            'created_at' => now()->subDays(1),
        ]);

        $sandboxRef = 'TEST-old-demo';
        Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'paid',
            'is_sandbox' => true,
            'provider_ref' => $sandboxRef,
            'paid_at' => now()->subMonths(1),
            'created_at' => now()->subMonths(1),
        ]);

        $response = $this->get('/settings/billing')->assertOk();

        // Live receipt link is wired and opens in a new tab.
        $response->assertSee(__('bill.history.viewReceipt'))
            ->assertSee(ChapaService::receiptUrlFor($liveRef), false)
            ->assertSee('target="_blank"', false);

        // Sandbox row stays out of the live UI entirely.
        $response->assertDontSee(ChapaService::receiptUrlFor($sandboxRef), false);

        // No sandbox banner on a live school.
        $response->assertDontSee(__('bill.sandbox.banner'));
    }

    public function test_no_receipt_link_for_pending_subs(): void
    {
        // Pending rows haven't been verified yet so there's no Chapa
        // reference to link to. Receipt link must not render even though
        // the history row itself is shown.
        $ctx = $this->actingAsPrincipal();

        Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'pending',
            'created_at' => now()->subMinutes(2),
        ]);

        $this->get('/settings/billing')
            ->assertOk()
            ->assertDontSee(__('bill.history.viewReceipt'))
            ->assertDontSee('chapa.link/payment-receipt');
    }

    public function test_no_receipt_link_when_provider_ref_is_a_legacy_tx_ref(): void
    {
        // Older verifyTransaction() fell back to our merchant tx_ref when
        // Chapa's `reference` field was absent. Those rows still exist in
        // production data — they must NOT render a receipt link, because
        // chapa.link/payment-receipt/tmh_xxx 404s. The defensive check in
        // ChapaService::receiptUrlFor must catch the `tmh_` prefix even
        // though the row is otherwise shaped like a successful payment.
        $ctx = $this->actingAsPrincipal([
            'school' => [
                'plan' => 'school',
                'current_period_end' => now()->addMonths(2),
            ],
        ]);

        Subscription::create([
            'id' => 'tmh_legacy01_abcdef012345',  // also the provider_ref
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'paid',
            'provider_ref' => 'tmh_legacy01_abcdef012345',
            'paid_at' => now()->subDays(7),
            'period_end' => now()->addMonths(2),
            'created_at' => now()->subDays(7),
        ]);

        $this->get('/settings/billing')
            ->assertOk()
            ->assertDontSee(__('bill.history.viewReceipt'))
            ->assertDontSee('chapa.link/payment-receipt');
    }
}

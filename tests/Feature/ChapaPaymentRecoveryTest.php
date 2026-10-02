<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Services\ChapaService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A principal can pay and close the tab before the return page loads.
 * If Chapa's webhook doesn't land either, the payment is real at Chapa
 * but still pending here. These pin the two paths that recover it:
 * Chapa's GET callback_url, and the hourly expired-checkout sweep.
 */
class ChapaPaymentRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function pendingSub(bool $expired = true): Subscription
    {
        $ctx = $this->actingAsPrincipal([
            'school' => ['plan' => 'trial', 'trial_ends_at' => now()->addDays(7)],
        ]);
        TenantContext::clear();

        return Subscription::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'plan' => 'school',
            'amount' => 11800,
            'currency' => 'ETB',
            'status' => 'pending',
            'checkout_expires_at' => $expired ? now()->subMinute() : now()->addHour(),
            'created_at' => now()->subHours(2),
        ]);
    }

    private function chapaSays(string $status): void
    {
        config(['services.chapa.secret_key' => 'CHASECK-test']);
        Http::fake(['api.chapa.co/*' => Http::response([
            'status' => 'success',
            'data' => ['status' => $status, 'amount' => 11800, 'reference' => 'APchapa123'],
        ])]);
    }

    public function test_sweep_activates_an_expired_checkout_that_was_paid(): void
    {
        $sub = $this->pendingSub();
        $this->chapaSays('success');

        $cancelled = app(ChapaService::class)->cancelStalePendings();

        $this->assertSame(0, $cancelled);
        $this->assertSame('paid', $sub->fresh()->status);
        $this->assertSame('school', $sub->school()->first()->plan);
    }

    public function test_sweep_cancels_an_expired_checkout_chapa_says_was_not_paid(): void
    {
        $sub = $this->pendingSub();
        $this->chapaSays('failed');

        $this->assertSame(1, app(ChapaService::class)->cancelStalePendings());
        $this->assertSame('cancelled', $sub->fresh()->status);
    }

    public function test_sweep_leaves_the_checkout_pending_when_chapa_is_unreachable(): void
    {
        $sub = $this->pendingSub();
        config(['services.chapa.secret_key' => 'CHASECK-test']);
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->assertSame(0, app(ChapaService::class)->cancelStalePendings());
        $this->assertSame('pending', $sub->fresh()->status);
    }

    public function test_get_callback_activates_when_chapa_confirms_payment(): void
    {
        $sub = $this->pendingSub(expired: false);
        $this->chapaSays('success');

        $this->get('/api/webhooks/chapa?trx_ref='.$sub->id.'&status=success')->assertOk();

        $this->assertSame('paid', $sub->fresh()->status);
    }

    public function test_get_callback_never_trusts_the_request(): void
    {
        // A forged ?status=success must not activate, and a call while the
        // payment is still in flight must not mark it failed.
        $sub = $this->pendingSub(expired: false);
        $this->chapaSays('pending');

        $this->get('/api/webhooks/chapa?trx_ref='.$sub->id.'&status=success')->assertOk();

        $this->assertSame('pending', $sub->fresh()->status);
    }
}

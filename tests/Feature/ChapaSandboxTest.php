<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthSchool;
use App\Models\AdminAction;
use App\Models\School;
use App\Models\Session as SessionRow;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ChapaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the per-school Chapa sandbox flag.
 *
 * The flag lets sales spin up demo schools that hit Chapa's TEST keys
 * end-to-end — Subscribe button → /transaction/initialize → checkout
 * URL → webhook signed with the test webhook secret → school flips to
 * paid. Real schools never touch the test keys; the flag is per-school
 * and frozen onto each Subscription at init time.
 */
class ChapaSandboxTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsSuperAdmin(): User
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

        $admin = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => 'platform-admin',
            'name' => 'Platform Admin',
            'email' => 'admin@example.test',
            'phone' => '0911000999',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'super_admin',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_enabled_at' => now(),
            'created_at' => now(),
        ]);

        $sessionId = Str::random(64);
        SessionRow::create([
            'id' => $sessionId,
            'user_id' => $admin->id,
            'expires_at' => now()->addDays(30),
            'last_activity_at' => now(),
        ]);
        $this->withUnencryptedCookie(AuthSchool::SESSION_COOKIE, $sessionId);

        return $admin;
    }

    public function test_admin_can_toggle_school_into_chapa_sandbox(): void
    {
        $this->actingAsSuperAdmin();

        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Demo Bole Primary',
            'phone' => '0911000111',
            'license_number' => 'L-DEMO',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(14),
        ]);

        $this->assertFalse((bool) $school->chapa_sandbox, 'fresh schools are live by default');

        $this->post('/admin/schools/'.$school->id.'/chapa-sandbox', [
            'sandbox' => '1',
            'reason' => 'Sales call with Bole Primary on 2026-05-06 — needs the full checkout flow as a demo without any money moving.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue((bool) School::find($school->id)->chapa_sandbox);

        $audit = AdminAction::where('school_id', $school->id)->where('action', 'set_chapa_sandbox')->first();
        $this->assertNotNull($audit, 'every flip must write an audit row');
        $this->assertSame(false, $audit->payload['previous'] ?? 'unset');
        $this->assertSame(true, $audit->payload['new'] ?? 'unset');
    }

    public function test_chapa_sandbox_route_requires_super_admin(): void
    {
        // Principals (or unauthenticated requests) hitting the toggle
        // must 403 — the SuperAdmin middleware is the gate, mirrors
        // every other /admin/* route.
        $ctx = $this->actingAsPrincipal();

        $this->post('/admin/schools/'.$ctx['school']->id.'/chapa-sandbox', [
            'sandbox' => '1',
            'reason' => 'Trying to escalate via crafted POST.',
        ])->assertForbidden();

        $this->assertFalse((bool) School::find($ctx['school']->id)->chapa_sandbox);
    }

    public function test_initialize_routes_sandbox_school_through_test_keys(): void
    {
        config([
            'services.chapa.secret_key' => 'CHASECK-LIVE-real-money',
            'services.chapa.sandbox_secret_key' => 'CHASECK_TEST-sandbox-only',
        ]);

        $ctx = $this->actingAsPrincipal(['school' => ['chapa_sandbox' => true]]);

        // Capture the bearer token Chapa would have seen.
        $captured = null;
        Http::fake([
            'api.chapa.co/*' => function ($request) use (&$captured) {
                $captured = $request->header('Authorization')[0] ?? null;

                return Http::response([
                    'status' => 'success',
                    'data' => ['checkout_url' => 'https://checkout.chapa.co/demo'],
                ], 200);
            },
        ]);

        $r = app(ChapaService::class)->initialize(
            $ctx['school']->id,
            $ctx['user']->id,
            'school',
            'https://temhirt.test',
        );

        $this->assertTrue($r['ok'], 'initialize must succeed for sandbox school');
        $this->assertSame('Bearer CHASECK_TEST-sandbox-only', $captured,
            'sandbox-flagged school must hit Chapa with the TEST secret, not the live key');

        // The subscription row freezes is_sandbox=true so the webhook
        // verifier picks the matching secret no matter when it lands.
        $sub = Subscription::find($r['txRef']);
        $this->assertNotNull($sub);
        $this->assertTrue((bool) $sub->is_sandbox,
            'is_sandbox must persist on the subscription so the webhook routes to the right secret');
    }

    public function test_initialize_routes_live_school_through_live_keys(): void
    {
        config([
            'services.chapa.secret_key' => 'CHASECK-LIVE-real-money',
            'services.chapa.sandbox_secret_key' => 'CHASECK_TEST-sandbox-only',
        ]);

        // Default actingAsPrincipal() sets sms_sender + chapa_sandbox=false.
        $ctx = $this->actingAsPrincipal();

        $captured = null;
        Http::fake([
            'api.chapa.co/*' => function ($request) use (&$captured) {
                $captured = $request->header('Authorization')[0] ?? null;

                return Http::response([
                    'status' => 'success',
                    'data' => ['checkout_url' => 'https://checkout.chapa.co/demo'],
                ], 200);
            },
        ]);

        $r = app(ChapaService::class)->initialize(
            $ctx['school']->id,
            $ctx['user']->id,
            'school',
            'https://temhirt.test',
        );

        $this->assertTrue($r['ok']);
        $this->assertSame('Bearer CHASECK-LIVE-real-money', $captured,
            'unflagged school must use live keys');

        $sub = Subscription::find($r['txRef']);
        $this->assertFalse((bool) $sub->is_sandbox);
    }

    public function test_webhook_signature_matches_against_either_secret(): void
    {
        config([
            'services.chapa.webhook_secret' => 'live-webhook-secret',
            'services.chapa.sandbox_webhook_secret' => 'sandbox-webhook-secret',
        ]);

        $chapa = app(ChapaService::class);
        $body = '{"tx_ref":"tmh_demo_xyz"}';

        // Live secret signs → verifies.
        $live = hash_hmac('sha256', $body, 'live-webhook-secret');
        $this->assertTrue($chapa->verifyWebhookSignature($body, $live),
            'live-signed webhook must verify');

        // Sandbox secret signs → verifies (same handler covers both).
        $sandbox = hash_hmac('sha256', $body, 'sandbox-webhook-secret');
        $this->assertTrue($chapa->verifyWebhookSignature($body, $sandbox),
            'sandbox-signed webhook must verify');

        // Forged signature with no matching secret rejects.
        $this->assertFalse($chapa->verifyWebhookSignature($body, 'bogus'));
    }

    public function test_initialize_payload_sets_hide_receipt_so_chapa_skips_in_flight_page(): void
    {
        // Without meta.hide_receipt, Chapa shows their own confirmation
        // screen on checkout.chapa.co/checkout/(test-)payment-receipt/<ref>
        // for several seconds before redirecting to our return_url. We
        // already render the post-payment success banner + receipt link
        // ourselves on /settings/billing, so the Chapa-hosted page is
        // duplicate UX — the flag tells Chapa to skip it.
        config(['services.chapa.secret_key' => 'CHASECK-LIVE-real']);

        $ctx = $this->actingAsPrincipal();

        $payload = null;
        Http::fake([
            'api.chapa.co/*' => function ($request) use (&$payload) {
                $payload = $request->data();

                return Http::response([
                    'status' => 'success',
                    'data' => ['checkout_url' => 'https://checkout.chapa.co/demo'],
                ], 200);
            },
        ]);

        app(ChapaService::class)->initialize(
            $ctx['school']->id,
            $ctx['user']->id,
            'school',
            'https://temhirt.test',
        );

        $this->assertNotNull($payload, 'initialize must POST to Chapa');
        $this->assertSame(true, $payload['meta']['hide_receipt'] ?? null,
            'meta.hide_receipt must be true so Chapa skips the in-flight receipt page');
    }

    public function test_initialize_refuses_when_sandbox_key_missing(): void
    {
        config([
            'services.chapa.secret_key' => 'CHASECK-LIVE-real',
            'services.chapa.sandbox_secret_key' => null,
        ]);

        $ctx = $this->actingAsPrincipal(['school' => ['chapa_sandbox' => true]]);

        $r = app(ChapaService::class)->initialize(
            $ctx['school']->id,
            $ctx['user']->id,
            'school',
            'https://temhirt.test',
        );

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('SANDBOX', $r['error'],
            'error must point at the missing sandbox config so the operator knows what to fix');
    }
}

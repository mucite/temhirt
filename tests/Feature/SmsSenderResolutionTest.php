<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SmsMessage;
use App\Services\SmsService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * SMS sender ID resolution + the "refuse send when not allocated" gate.
 *
 * Resolution chain (single source of truth in SmsService::resolveSender):
 *   1. school.sms_sender                      (per-school override)
 *   2. School::find('platform-admin').sms_sender (platform-wide allocation)
 *   3. config('services.sms.sender')          (env SMS_SENDER fallback)
 *
 * NULL/empty at every layer → resolveSender returns null → SmsService
 * refuses to send and logs a warning. No literal sentinel value leaks
 * to the gateway under any circumstance — the only valid empty signal
 * is null.
 */
class SmsSenderResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_school_sender_takes_precedence(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['sms_sender' => 'BOLE01']]);
        config(['services.sms.sender' => 'ENVFB']);
        School::find('platform-admin')?->update(['sms_sender' => 'PLATFRM']);

        $resolved = app(SmsService::class)->resolveSender($ctx['school']->id);
        $this->assertSame('BOLE01', $resolved);
    }

    public function test_falls_through_to_platform_admin_when_school_unset(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['sms_sender' => null]]);
        config(['services.sms.sender' => 'ENVFB']);
        School::firstOrCreate(
            ['id' => 'platform-admin'],
            [
                'name' => 'Platform Admin',
                'phone' => '0911000000',
                'license_number' => 'L-PLATFORM',
                'region' => 'Addis Ababa',
                'city' => 'Addis',
                'kyc_status' => 'verified',
                'plan' => 'trial',
            ]
        )->update(['sms_sender' => 'PLATFRM']);

        $resolved = app(SmsService::class)->resolveSender($ctx['school']->id);
        $this->assertSame('PLATFRM', $resolved);
    }

    public function test_falls_through_to_env_when_school_and_platform_unset(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['sms_sender' => null]]);
        config(['services.sms.sender' => 'ENVFB']);

        // Ensure no platform-admin row exists.
        School::where('id', 'platform-admin')->delete();

        $resolved = app(SmsService::class)->resolveSender($ctx['school']->id);
        $this->assertSame('ENVFB', $resolved);
    }

    public function test_returns_null_when_nothing_is_allocated_anywhere(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['sms_sender' => null]]);
        config(['services.sms.sender' => null]);
        School::where('id', 'platform-admin')->delete();

        $resolved = app(SmsService::class)->resolveSender($ctx['school']->id);
        $this->assertNull($resolved,
            'no layer configured → resolver returns null so callers refuse the send');
    }

    public function test_send_refuses_and_logs_when_sender_unallocated(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['sms_sender' => null]]);
        config(['services.sms.sender' => null]);
        School::where('id', 'platform-admin')->delete();

        $spy = Log::spy();

        $result = app(SmsService::class)->send(
            $ctx['school']->id,
            'Tadesse',
            '0911222333',
            'phone_otp',
            ['code' => '123456', 'schoolName' => 'Test School'],
            'am',
        );

        $this->assertFalse($result['ok'], 'send must refuse when no sender is allocated');

        $row = TenantContext::runWithout(fn () => SmsMessage::where('school_id', $ctx['school']->id)->first());
        $this->assertNotNull($row, 'a failed audit row must be written');
        $this->assertSame('failed', $row->status);
        $this->assertSame(__('sms.error.senderNotAllocated'), $row->error_message,
            'the row must carry the rendered senderNotAllocated reason, not a generic rejection');

        // phpstan can't follow Mockery's LegacyMockInterface chain.
        // @phpstan-ignore-next-line method.notFound
        $spy->shouldHaveReceived('warning')
            // @phpstan-ignore-next-line method.notFound
            ->once()
            // @phpstan-ignore-next-line method.notFound
            ->withArgs(fn ($msg, $logCtx = []) => str_contains((string) $msg, 'sender not allocated')
                && ($logCtx['school_id'] ?? null) === $row->school_id
            );
    }

    public function test_broadcast_refuses_whole_batch_when_sender_unallocated(): void
    {
        $ctx = $this->actingAsPrincipal(['school' => ['sms_sender' => null]]);
        config(['services.sms.sender' => null]);
        School::where('id', 'platform-admin')->delete();

        $result = app(SmsService::class)->broadcast(
            $ctx['school']->id,
            [
                ['name' => 'A', 'phone' => '0911222333', 'language' => 'am'],
                ['name' => 'B', 'phone' => '0911222334', 'language' => 'am'],
                ['name' => 'C', 'phone' => '0911222335', 'language' => 'en'],
            ],
            'announce_general',
            ['title' => 'T', 'body' => 'B', 'schoolName' => 'Test School'],
        );

        $this->assertSame(3, $result['total']);
        $this->assertSame(0, $result['succeeded']);
        $this->assertSame(3, $result['failed']);

        $rows = TenantContext::runWithout(fn () => SmsMessage::where('school_id', $ctx['school']->id)->get());
        $this->assertCount(3, $rows);
        foreach ($rows as $r) {
            $this->assertSame('failed', $r->status);
        }
    }

    public function test_no_sentinel_placeholder_anywhere(): void
    {
        // Create a school with explicitly-null sender. Walk every fallback
        // back to its raw column / config — none must contain a sentinel
        // value. The only valid empty signal is null.
        $ctx = $this->actingAsPrincipal(['school' => ['sms_sender' => null]]);
        config(['services.sms.sender' => null]);
        School::where('id', 'platform-admin')->delete();

        $school = School::find($ctx['school']->id);
        $this->assertNull($school->sms_sender,
            'fresh-without-allocation school must have NULL, no sentinel');
        $this->assertNull($school->effectiveSmsSender());
        $this->assertNull(School::platformDefaultSender());
    }
}

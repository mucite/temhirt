<?php

namespace Tests\Unit;

use App\Models\School;
use App\Models\SmsMessage;
use App\Services\BillingGate;
use App\Services\ChapaService;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use App\Sms\Segments;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\FakeSmsGateway;
use Tests\TestCase;

/**
 * The billing caps budget SMS *segments*, not rows.
 *
 * A row is not a fixed amount of money. Amharic is UCS-2 — 70 characters
 * per segment, 67 once multipart — so a normal template is two segments
 * and an announcement composed at the validator's ceiling (255-char
 * title + 500-char body) is twelve. While the caps counted rows, one
 * school-wide maximum-length announcement reached 800 parents for 800 of
 * the monthly allowance while billing twelve times that: the cap bounded
 * messages but not money.
 *
 * These tests pin the arithmetic that closes that hole.
 */
class SegmentBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Pin the clock inside the 06:00-21:00 Addis send window.
        //
        // These tests assert that a send is refused by the *billing* gate.
        // The quiet-hour gate runs first and defers an out-of-window bulk
        // to status='scheduled', which bulkLogAndReturn counts as a
        // success — so every one of them passed during Addis daytime and
        // failed at night, including in CI, which runs whenever someone
        // pushes. 2026-04-15 07:00 UTC is 10:00 Addis on a Wednesday:
        // inside the window, and a class day, matching the convention the
        // rest of the suite already uses (see SmsServiceTest).
        Carbon::setTestNow('2026-04-15 07:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function school(array $attrs = []): School
    {
        return School::create(array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'S',
            'phone' => '0911000111',
            'license_number' => 'L',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'standard',
            'trial_ends_at' => null,
            'current_period_end' => now()->addDays(20),
            // Without an allocated sender every send refuses before it
            // reaches the billing gate, which would make these tests pass
            // for the wrong reason.
            'sms_sender' => 'TEMHIRT',
        ], $attrs));
    }

    private function svc(): SmsService
    {
        return $this->app->make(SmsService::class);
    }

    /** GSM-7 vs UCS-2 boundaries, single and multipart. */
    public function test_segment_counting_matches_the_encoding_rules(): void
    {
        // GSM-7: 160 in one segment, 153 per segment once multipart.
        $this->assertSame(1, Segments::count(str_repeat('a', 160)));
        $this->assertSame(2, Segments::count(str_repeat('a', 161)));
        $this->assertSame(2, Segments::count(str_repeat('a', 306)));
        $this->assertSame(3, Segments::count(str_repeat('a', 307)));

        // UCS-2: 70 in one segment, 67 per segment once multipart.
        $this->assertSame(1, Segments::count(str_repeat('ሀ', 70)));
        $this->assertSame(2, Segments::count(str_repeat('ሀ', 71)));
        $this->assertSame(2, Segments::count(str_repeat('ሀ', 134)));
        $this->assertSame(3, Segments::count(str_repeat('ሀ', 135)));

        // One non-GSM character forces the whole body to UCS-2 — which is
        // why even the English templates are two segments: they all carry
        // an em dash.
        $this->assertTrue(Segments::isGsm7('Plain ASCII body'));
        $this->assertFalse(Segments::isGsm7('Plain ASCII body — with an em dash'));

        // Extension-table characters cost two septets each.
        $this->assertSame(1, Segments::count(str_repeat('€', 80)));
        $this->assertSame(2, Segments::count(str_repeat('€', 81)));

        // An empty body still bills as one segment.
        $this->assertSame(1, Segments::count(''));
    }

    /** Every row stores what it will be billed for. */
    public function test_sent_rows_record_their_segment_count(): void
    {
        $s = $this->school();

        $this->svc()->send(
            $s->id, 'P', '0911000111', 'announce_general',
            ['title' => 'T', 'body' => str_repeat('ሀ', 200), 'schoolName' => 'S'],
            'am',
        );

        $row = SmsMessage::where('school_id', $s->id)->firstOrFail();
        $this->assertSame(Segments::count($row->body), $row->segments);
        $this->assertGreaterThan(1, $row->segments, 'a 200-character Amharic body is multipart');
    }

    /**
     * The regression that motivated the whole change: a long broadcast
     * must be refused on segments even when the recipient count would
     * comfortably fit a message-based cap.
     */
    public function test_long_broadcast_is_refused_on_segments_not_recipient_count(): void
    {
        $s = $this->school();

        // Leave room for 100 segments — comfortably more than the 20
        // recipients below, so a recipient-count gate would let this
        // through. At ~12 segments each they need ~240.
        $this->seedSegments($s, BillingGate::MONTHLY_SEGMENT_CAP - 100);

        $recipients = [];
        for ($i = 0; $i < 20; $i++) {
            $recipients[] = ['name' => 'P'.$i, 'phone' => '09110001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'language' => 'am'];
        }

        $result = $this->svc()->broadcast(
            $s->id, $recipients, 'announce_general',
            ['title' => str_repeat('ሀ', 255), 'body' => str_repeat('ሀ', 500), 'schoolName' => 'S'],
        );

        $this->assertSame(20, $result['total']);
        $this->assertSame(0, $result['succeeded'], 'over-cap broadcast must not reach the gateway');
        $this->assertSame(20, $result['failed']);

        $gateway = $this->app->make(SmsGateway::class);
        $this->assertInstanceOf(FakeSmsGateway::class, $gateway);
        $this->assertSame(0, $gateway->countOfKind('bulkSendSameBody'));

        // Refused by the monthly segment budget specifically — not by a
        // missing sender, quiet hours, or anything else that would make
        // this test pass without exercising the fix.
        $logged = SmsMessage::where('school_id', $s->id)->where('status', 'failed')->firstOrFail();
        $this->assertStringContainsString(
            __('sms.gate.broadcastOverMonthly', ['remaining' => 100, 'needed' => 240]),
            $logged->error_message ?? '',
        );
    }

    /** The same 20 recipients go through when the bodies are short. */
    public function test_short_broadcast_of_the_same_size_still_sends(): void
    {
        $s = $this->school();
        $this->seedSegments($s, BillingGate::MONTHLY_SEGMENT_CAP - 100);

        $recipients = [];
        for ($i = 0; $i < 20; $i++) {
            $recipients[] = ['name' => 'P'.$i, 'phone' => '09110001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'language' => 'am'];
        }

        $result = $this->svc()->broadcast(
            $s->id, $recipients, 'announce_general',
            ['title' => 'ሀ', 'body' => 'ሀ', 'schoolName' => 'S'],
        );

        $this->assertSame(20, $result['succeeded'], 'short bodies fit the remaining segment budget');
    }

    /**
     * The monthly bucket depletes by segments, not by rows — asserted
     * through the send gate rather than by reading BillingGate's internal
     * array, so it pins the behaviour a school actually experiences.
     *
     * History is seeded as 3-segment rows: if the bucket counted rows,
     * a third of the budget would be consumed and both sends below would
     * go through.
     */
    public function test_monthly_bucket_depletes_by_segments_not_rows(): void
    {
        // Seed all but 4 segments of the month, as 3-segment rows.
        $s = $this->school();
        $this->seedSegments($s, BillingGate::MONTHLY_SEGMENT_CAP - 4, perRow: 3);

        // Two recipients × a 2-segment body = exactly the 4 remaining.
        $twoSegmentBody = ['title' => str_repeat('ሀ', 40), 'body' => str_repeat('ሀ', 40), 'schoolName' => 'S'];
        $fits = $this->svc()->broadcast(
            $s->id,
            [
                ['name' => 'A', 'phone' => '0911000101', 'language' => 'am'],
                ['name' => 'B', 'phone' => '0911000102', 'language' => 'am'],
            ],
            'announce_general',
            $twoSegmentBody,
        );
        $this->assertSame(2, $fits['succeeded'], 'a send that exactly fits the remaining segments must go through');

        // BillingGate memoizes status per process for the lifetime of one
        // request; the queue jobs flush it between invocations for exactly
        // this reason, and the second send here is a separate "request".
        BillingGate::flush();

        // The bucket is now empty, so one more of the same is refused.
        $overflows = $this->svc()->broadcast(
            $s->id,
            [['name' => 'C', 'phone' => '0911000103', 'language' => 'am']],
            'announce_general',
            $twoSegmentBody,
        );
        $this->assertSame(0, $overflows['succeeded'], 'the segment budget is spent');
        $this->assertSame(1, $overflows['failed']);
    }

    /**
     * A school that exhausts the monthly segment allowance can buy a
     * top-up and keep sending — the balance is denominated in segments,
     * so a long message spends more of it than a short one.
     *
     * ChapaService sells the bundle as "1,000 messages" and credits 2,000
     * segments; this pins that the gate spends it correctly.
     */
    public function test_topup_credits_segments_and_revives_an_exhausted_school(): void
    {
        $s = $this->school();
        $this->seedSegments($s, BillingGate::MONTHLY_SEGMENT_CAP);

        $twoSegmentBody = ['title' => str_repeat('ሀ', 40), 'body' => str_repeat('ሀ', 40), 'schoolName' => 'S'];
        $recipient = [['name' => 'A', 'phone' => '0911000101', 'language' => 'am']];

        $blocked = $this->svc()->broadcast($s->id, $recipient, 'announce_general', $twoSegmentBody);
        $this->assertSame(0, $blocked['succeeded'], 'monthly allowance is spent');

        // Buy the bundle: 2,000 segments of headroom.
        $credits = (int) (ChapaService::plans()['topup_1k']['smsCredits'] ?? 0);
        $this->assertSame(2000, $credits, 'the bundle is credited in segments');
        $s->update(['sms_topup_balance' => $credits]);
        BillingGate::flush();

        $revived = $this->svc()->broadcast($s->id, $recipient, 'announce_general', $twoSegmentBody);
        $this->assertSame(1, $revived['succeeded'], 'top-up restores sending past the monthly allowance');

        // The 2-segment send spent 2 segments of the balance, not 1 row.
        $this->assertSame($credits - 2, (int) $s->fresh()->sms_topup_balance);
    }

    /** Public copy quotes messages; the gate enforces segments. */
    public function test_message_allowances_derive_from_the_segment_caps(): void
    {
        $per = (float) config('services.sms.avg_segments');

        $this->assertSame(
            (int) floor(BillingGate::MONTHLY_SEGMENT_CAP / $per),
            BillingGate::monthlyMessageAllowance(),
        );
        $this->assertSame(
            (int) floor(BillingGate::TRIAL_SEGMENT_CAP / $per),
            BillingGate::trialMessageAllowance(),
        );
    }

    /**
     * Seed $total segments of billable history, $perRow segments per row.
     *
     * Dated five days back on purpose: the monthly bucket is what these
     * tests are about, and seeding today would exhaust the separate daily
     * ceiling first and refuse the send for the wrong reason.
     */
    private function seedSegments(School $school, int $total, int $perRow = 1): void
    {
        $row = fn (int $segments) => [
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'recipient_name' => 'P',
            'recipient_phone' => '0911000111',
            'body' => 'b',
            'segments' => $segments,
            'type' => 'announce',
            'status' => 'sent',
            'created_at' => now()->subDays(5),
        ];

        // Exactly $total segments: full rows plus one remainder row.
        // Rounding up here would silently over-seed and make a test that
        // depends on the precise remaining budget fail for the wrong
        // reason.
        $rows = array_map($row, array_fill(0, intdiv($total, $perRow), $perRow));
        if ($remainder = $total % $perRow) {
            $rows[] = $row($remainder);
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            SmsMessage::insert($chunk);
        }
    }
}

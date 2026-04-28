<?php

namespace Tests\Unit;

use App\Models\School;
use App\Services\BillingGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * status() is memoized per process so a single SmsService::send() loop
 * doesn't recompute it for every recipient. flush() clears the memo
 * between job invocations so a long-lived queue worker doesn't serve
 * stale plan state across jobs.
 */
class BillingGateMemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_second_call_in_same_request_hits_no_db(): void
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'M',
            'phone' => '0911000000',
            'license_number' => 'L',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);

        $first = BillingGate::status($school->id);

        // Count queries during the second call. With memoization in place
        // there should be zero — the answer comes from the static array.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $second = BillingGate::status($school->id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($first, $second, 'memoized result must match first call');
        $this->assertCount(0, $queries, 'second call should hit no database');
    }

    public function test_flush_clears_the_memo(): void
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'M',
            'phone' => '0911000000',
            'license_number' => 'L',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);

        BillingGate::status($school->id);  // populate memo
        BillingGate::flush();

        DB::enableQueryLog();
        BillingGate::status($school->id);  // must recompute
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertGreaterThan(0, count($queries), 'after flush(), status() must hit the DB again');
    }
}

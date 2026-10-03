<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\BillingGate;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Laravel Cloud's scheduler runs `schedule:run` every minute, and a task
 * that throws only shows up in a log nobody reads. This pins the schedule
 * down: every expected task is registered, the Plesk-era leftovers are
 * gone, and every task runs cleanly against an empty database.
 */
class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED = [
        'prune-expired-sessions',
        'prune-stale-invites',
        'prune-reset-tokens',
        'prune-stale-drafts',
        'prune-old-sms',
        'billing-reminders',
        'cancel-stale-checkouts',
        'deliver-scheduled-sms',
        'roll-over-undelivered-sms',
        'prune-failed-jobs',
        'prune-expired-cache',
        'fail-stuck-pending-sms',
    ];

    private function events(): Collection
    {
        return collect(app(Schedule::class)->events())->keyBy->description;
    }

    public function test_every_expected_task_is_registered_on_one_server(): void
    {
        $events = $this->events();

        $this->assertEqualsCanonicalizing(self::EXPECTED, $events->keys()->all());
        foreach ($events as $name => $event) {
            $this->assertTrue($event->onOneServer, "{$name} must run on one server");
        }
    }

    public function test_every_callback_task_runs_without_throwing(): void
    {
        $this->events()
            ->filter(fn ($event) => $event instanceof CallbackEvent)
            ->each(fn ($event) => $event->run($this->app));

        $this->addToAssertionCount(1);
    }

    public function test_failed_job_pruning_command_succeeds(): void
    {
        // prune-failed-jobs is a command event; running it through the
        // event would spawn a subprocess outside the test database.
        $this->artisan('queue:prune-failed', ['--hours' => 720])->assertSuccessful();
    }

    public function test_prune_expired_cache_deletes_only_expired_rows(): void
    {
        config(['cache.default' => 'database']);
        DB::table('cache')->insert([
            ['key' => 'stale', 'value' => 's:1:"x";', 'expiration' => time() - 60],
            ['key' => 'live', 'value' => 's:1:"x";', 'expiration' => time() + 3600],
        ]);
        DB::table('cache_locks')->insert([
            ['key' => 'stale-lock', 'owner' => 'a', 'expiration' => time() - 60],
            ['key' => 'live-lock', 'owner' => 'b', 'expiration' => time() + 3600],
        ]);

        $this->events()['prune-expired-cache']->run($this->app);

        $this->assertSame(['live'], DB::table('cache')->pluck('key')->all());
        $this->assertSame(['live-lock'], DB::table('cache_locks')->pluck('key')->all());
    }

    public function test_external_cron_tick_route_is_gone(): void
    {
        // Cloud runs the scheduler itself; the token-guarded HTTP pinger
        // from the Plesk era must not come back.
        $this->get('/internal/cron-tick?token=anything')->assertNotFound();
    }

    public function test_trial_ending_reminder_reaches_a_school_that_used_up_its_allowance(): void
    {
        // The reminder comes from the platform account, so the plan it is
        // warning about can't block it — and it doesn't spend the school's
        // own segments.
        Carbon::setTestNow('2026-04-15 05:00:00'); // Wed 08:00 Addis
        School::create([
            'id' => 'platform-admin',
            'name' => 'Temhirt Platform',
            'phone' => '0911000000',
            'license_number' => 'PLATFORM',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addYears(99),
        ]);
        $school = School::create([
            'id' => (string) Str::uuid(),
            'name' => 'Bole Primary',
            'phone' => '0911000111',
            'license_number' => 'L-REMIND',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'trial',
            'trial_ends_at' => now()->addHours(24),
        ]);
        User::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'name' => 'Abebe Kebede',
            'email' => 'abebe@example.test',
            'phone' => '0933169421',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'principal',
        ]);
        DB::table('sms_messages')->insert([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'recipient_name' => 'seed',
            'recipient_phone' => '0911999000',
            'body' => 'seed',
            'segments' => BillingGate::TRIAL_SEGMENT_CAP,
            'type' => 'custom',
            'status' => 'sent',
            'created_at' => now()->subDay(),
        ]);
        $this->assertFalse(BillingGate::status($school->id)['active']);
        BillingGate::flush();

        $this->events()['billing-reminders']->run($this->app);

        $reminder = SmsMessage::where('related_id', $school->id)->sole();
        $this->assertSame('platform-admin', $reminder->school_id);
        $this->assertSame('sent', $reminder->status);
        $this->assertSame('0933169421', $reminder->recipient_phone);
    }
}

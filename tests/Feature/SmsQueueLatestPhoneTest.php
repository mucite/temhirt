<?php

namespace Tests\Feature;

use App\Jobs\BroadcastAnnouncementSms;
use App\Jobs\SendPerRecipientSms;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Services\Sms\SmsGateway;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\FakeSmsGateway;
use Tests\TestCase;

/**
 * The two queued SMS jobs (per-recipient, broadcast) freeze a student
 * *id* at dispatch time, then re-resolve parent_phone inside handle()
 * against the live row. This guarantees that when a parent updates
 * their phone between "request returns" and "worker runs the job"
 * — quiet-hour deferral, retry backoff, ordinary worker lag — the
 * SMS lands on the *current* number, not the one captured at click
 * time.
 *
 * Without this, an admin who fixes a typo'd parent_phone in the
 * student record at 08:55 still has the 08:50 attendance SMS deliver
 * to the wrong number when quiet-hours releases at 09:00.
 */
class SmsQueueLatestPhoneTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_per_recipient_job_uses_phone_at_handle_time_not_dispatch_time(): void
    {
        // Wed 11:00 Addis — inside the 06:00-21:00 send window, so the
        // gateway actually gets called and we can inspect the phone it
        // received. Sunday is hard-blocked; avoid it.
        Carbon::setTestNow('2026-04-15 08:00:00');

        $ctx = $this->actingAsPrincipal();

        $student = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Tadesse',
            'parent_phone' => '0911000001',   // OLD — captured at dispatch
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]);

        // Construct the job exactly as AttendanceController would.
        $job = new SendPerRecipientSms(
            schoolId: $ctx['school']->id,
            studentIds: [$student->id],
            templateId: 'absent_alert',
            perStudentVars: [$student->id => ['childName' => $student->name]],
            sharedVars: [
                'schoolName' => $ctx['school']->name,
                'schoolPhone' => $ctx['school']->phone,
            ],
            sentBy: $ctx['user']->id,
        );

        // Parent updates their number AFTER the job is queued but BEFORE
        // the worker runs it. The job must read the new value.
        $student->update(['parent_phone' => '0922999999']);

        /** @var FakeSmsGateway $gateway */
        $gateway = $this->app->make(SmsGateway::class);
        $job->handle(app(SmsService::class));

        // Single recipient → SmsService falls through to gateway->send()
        // (the bulk endpoint misbehaves on single-entry payloads). What
        // we care about is the phone, regardless of which kind fired.
        $this->assertCount(1, $gateway->calls,
            'gateway should have been called exactly once');
        $this->assertSame('send', $gateway->calls[0]['kind']);
        $this->assertSame('0922999999', $gateway->calls[0]['payload']['to'],
            'queued SMS must use the LATEST parent_phone, not the snapshot frozen at dispatch');
    }

    public function test_broadcast_job_uses_phone_at_handle_time_not_dispatch_time(): void
    {
        Carbon::setTestNow('2026-04-15 08:00:00');

        $ctx = $this->actingAsPrincipal();

        $student = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Tadesse',
            'parent_phone' => '0911000001',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]);

        $job = new BroadcastAnnouncementSms(
            schoolId: $ctx['school']->id,
            studentIds: [$student->id],
            templateId: 'announce_general',
            variables: [
                'title' => 'Parent meeting',
                'body' => 'Friday 4pm',
                'schoolName' => $ctx['school']->name,
            ],
            relatedId: null,
            sentBy: $ctx['user']->id,
        );

        $student->update(['parent_phone' => '0922999999']);

        /** @var FakeSmsGateway $gateway */
        $gateway = $this->app->make(SmsGateway::class);
        $job->handle(app(SmsService::class));

        $this->assertCount(1, $gateway->calls);
        $this->assertSame('send', $gateway->calls[0]['kind']);
        $this->assertSame('0922999999', $gateway->calls[0]['payload']['to'],
            'queued announcement broadcast must route to the LATEST parent_phone');
    }

    public function test_per_recipient_job_drops_students_deleted_between_dispatch_and_handle(): void
    {
        // If a student row is gone at handle() time (rare — hard delete
        // between dispatch and worker), the job should silently drop
        // them rather than crash on a null phone.
        Carbon::setTestNow('2026-04-15 08:00:00');

        $ctx = $this->actingAsPrincipal();

        $survivor = Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Tadesse',
            'parent_phone' => '0911000001',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]);

        $deletedId = (string) Str::uuid();
        Student::create([
            'id' => $deletedId,
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Gone',
            'parent_name' => 'Removed',
            'parent_phone' => '0911000002',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]);

        $job = new SendPerRecipientSms(
            schoolId: $ctx['school']->id,
            studentIds: [$survivor->id, $deletedId],
            templateId: 'absent_alert',
            perStudentVars: [
                $survivor->id => ['childName' => 'Liya'],
                $deletedId => ['childName' => 'Gone'],
            ],
            sharedVars: [
                'schoolName' => $ctx['school']->name,
                'schoolPhone' => $ctx['school']->phone,
            ],
            sentBy: $ctx['user']->id,
        );

        Student::where('id', $deletedId)->delete();

        /** @var FakeSmsGateway $gateway */
        $gateway = $this->app->make(SmsGateway::class);
        $job->handle(app(SmsService::class));

        // Surviving student → gateway->send() with their phone.
        $this->assertCount(1, $gateway->calls,
            'deleted student should be silently skipped, only survivor sends');
        $this->assertSame('send', $gateway->calls[0]['kind']);
        $this->assertSame('0911000001', $gateway->calls[0]['payload']['to']);
    }

    public function test_a_retried_broadcast_does_not_text_parents_who_already_got_it(): void
    {
        // A crash after part of a broadcast went out makes the queue retry
        // the whole job; parents already texted must be skipped.
        Carbon::setTestNow('2026-04-15 08:00:00');
        $ctx = $this->actingAsPrincipal();
        $ids = [];
        foreach (['0911000001', '0911000002'] as $phone) {
            $ids[] = Student::create([
                'id' => (string) Str::uuid(),
                'school_id' => $ctx['school']->id,
                'class_id' => $ctx['class']->id,
                'name' => 'Kid '.$phone,
                'parent_name' => 'Parent',
                'parent_phone' => $phone,
                'parent_language' => 'am',
                'is_active' => true,
            ])->id;
        }
        $job = fn () => new BroadcastAnnouncementSms(
            schoolId: $ctx['school']->id,
            studentIds: $ids,
            templateId: 'announce_general',
            variables: ['title' => 'Meeting', 'body' => 'Friday 4pm', 'schoolName' => $ctx['school']->name],
            relatedId: 'announcement-1',
            sentBy: $ctx['user']->id,
        );

        $job()->handle(app(SmsService::class));
        $job()->handle(app(SmsService::class));

        $this->assertSame(2, SmsMessage::where('related_id', 'announcement-1')->count());
    }
}

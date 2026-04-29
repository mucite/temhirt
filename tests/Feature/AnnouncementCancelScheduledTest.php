<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Bulk cancel of all still-scheduled SMS rows for one announcement.
 * Mirrors the per-row sms-log cancel test, but for the announcement-
 * scoped flow (principal opens announcements list, sees "5 scheduled",
 * realises the date is wrong, hits cancel — all 5 flip atomically).
 */
class AnnouncementCancelScheduledTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function announcementWithScheduledSms(string $schoolId, string $createdBy, int $scheduled = 3, int $alreadySent = 0): Announcement
    {
        $ann = Announcement::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'class_id' => null,
            'title' => 'Test',
            'body' => 'Parent meeting Friday',
            'type' => 'general',
            'status' => 'sent',
            'sent_at' => now(),
            'sent_count' => $scheduled + $alreadySent,
            'created_by' => $createdBy,
            'created_at' => now(),
        ]);

        // Per-recipient SmsMessage rows the broadcast job would have
        // produced — some already through the gateway, some held by
        // the quiet gate.
        $rows = [];
        for ($i = 0; $i < $alreadySent; $i++) {
            $rows[] = $this->smsRow($schoolId, $ann->id, 'sent', sprintf('+25191100050%d', $i));
        }
        for ($i = 0; $i < $scheduled; $i++) {
            $rows[] = $this->smsRow($schoolId, $ann->id, 'scheduled', sprintf('+25191100060%d', $i));
        }
        TenantContext::runWithout(fn () => SmsMessage::insert($rows));

        return $ann;
    }

    private function smsRow(string $schoolId, string $relatedId, string $status, string $phone): array
    {
        return [
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'recipient_name' => 'P',
            'recipient_phone' => $phone,
            'body' => 'Test',
            'type' => 'announce',
            'status' => $status,
            'related_id' => $relatedId,
            'scheduled_for' => $status === 'scheduled' ? now()->addHours(8) : null,
            'sent_at' => $status === 'sent' ? now() : null,
            'created_at' => now(),
        ];
    }

    public function test_principal_can_bulk_cancel_only_scheduled_rows(): void
    {
        $ctx = $this->actingAsPrincipal();
        $ann = $this->announcementWithScheduledSms($ctx['school']->id, $ctx['user']->id, scheduled: 4, alreadySent: 2);

        $this->post('/announcements/'.$ann->id.'/cancel-scheduled')
            ->assertRedirect();

        $this->assertSame(4, SmsMessage::where('related_id', $ann->id)->where('status', 'cancelled')->count(),
            'all 4 scheduled rows must flip to cancelled');
        $this->assertSame(2, SmsMessage::where('related_id', $ann->id)->where('status', 'sent')->count(),
            'already-sent rows must stay sent — cancel is forward-only');
        $this->assertSame(0, SmsMessage::where('related_id', $ann->id)->where('status', 'scheduled')->count(),
            'no scheduled rows should remain after the bulk cancel');
    }

    public function test_teacher_can_only_cancel_their_own_announcement(): void
    {
        $ctx = $this->actingAsTeacher();

        // Announcement composed by someone else in the same school —
        // teacher is forbidden from bulk-cancelling it, mirrors the
        // per-row auth on sms-log cancel.
        $other = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'name' => 'Other Teacher', 'email' => 'other@example.test',
            'phone' => '0911000444',
            'password_hash' => Hash::make('hunter2hunter2'),
            'role' => 'teacher',
            'phone_verified_at' => now(), 'email_verified_at' => now(),
            'created_at' => now(),
        ]);
        $foreign = $this->announcementWithScheduledSms($ctx['school']->id, $other->id, scheduled: 2);
        $this->post('/announcements/'.$foreign->id.'/cancel-scheduled')->assertForbidden();
        $this->assertSame(2, SmsMessage::where('related_id', $foreign->id)->where('status', 'scheduled')->count());

        // Their own announcement → allowed.
        $own = $this->announcementWithScheduledSms($ctx['school']->id, $ctx['user']->id, scheduled: 2);
        $this->post('/announcements/'.$own->id.'/cancel-scheduled')->assertRedirect();
        $this->assertSame(2, SmsMessage::where('related_id', $own->id)->where('status', 'cancelled')->count());
    }

    public function test_too_late_when_no_scheduled_rows_remain(): void
    {
        $ctx = $this->actingAsPrincipal();
        $ann = $this->announcementWithScheduledSms($ctx['school']->id, $ctx['user']->id, scheduled: 0, alreadySent: 3);

        $this->post('/announcements/'.$ann->id.'/cancel-scheduled')
            ->assertRedirect()
            ->assertSessionHas('error');

        // No status flips.
        $this->assertSame(3, SmsMessage::where('related_id', $ann->id)->where('status', 'sent')->count());
        $this->assertSame(0, SmsMessage::where('related_id', $ann->id)->where('status', 'cancelled')->count());
    }
}

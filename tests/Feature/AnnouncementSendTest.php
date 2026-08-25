<?php

namespace Tests\Feature;

use App\Jobs\BroadcastAnnouncementSms;
use App\Models\Announcement;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression coverage for the principal announcement send-toast.
 *
 * Same shape as the attendance fix — when the school is outside the
 * 06:00–17:30 send window, the per-recipient quiet gate refuses every
 * SMS in the broadcast (logged status='skipped'). The previous toast
 * said "Queued for N parents — track delivery in the SMS log",
 * implying the messages would arrive on their own. They don't, until
 * the principal re-sends inside the window.
 */
class AnnouncementSendTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_send_toast_says_paused_when_outside_send_window(): void
    {
        Bus::fake();
        // 01:00 UTC = 04:00 Addis Ababa — before the 06:00 window opens.
        Carbon::setTestNow('2026-04-15 01:00:00');

        $ctx = $this->actingAsPrincipal();

        // One student in the class so buildRecipients() returns 1 row,
        // exercising the success path through the dedupe + dispatch.
        Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Tadesse',
            'parent_phone' => '0911222333',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]);

        $draft = Announcement::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'title' => 'Test',
            'body' => 'Parent meeting Friday',
            'type' => 'general',
            'status' => 'draft',
            'created_by' => $ctx['user']->id,
            'created_at' => now(),
        ]);

        $this->post('/announcements/'.$draft->id.'/send')
            ->assertSessionHasNoErrors();

        Bus::assertDispatched(BroadcastAnnouncementSms::class, 1);

        // Assert on the localized template rather than a literal: everything
        // up to the :time placeholder is stable in any UI language.
        $expected = explode('%time%', __('ann.compose.toastQueuedPaused', ['count' => 1, 'time' => '%time%']))[0];

        $this->assertStringContainsString(
            trim($expected),
            session('toast') ?? '',
            'after-hours announcement send should toast when SMS will deliver, not the misleading "Queued for delivery in the SMS log"'
        );
    }
}

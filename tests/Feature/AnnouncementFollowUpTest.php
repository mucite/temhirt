<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\School;
use App\Models\SmsMessage;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the "Send follow-up" flow on stale broadcasts. When an
 * announcement has rows that expired past their freshness window, the
 * principal sees an "Expired" badge on the index and a CTA that opens
 * the composer pre-filled with the source's body / title / audience.
 * They edit (or not) and ship a brand-new announcement; the original's
 * audit rows stay 'skipped' for forensics.
 */
class AnnouncementFollowUpTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function announcementWithExpiredSms(string $schoolId, ?string $createdBy, int $expired = 2, int $delivered = 3): Announcement
    {
        $ann = Announcement::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'class_id' => null,
            'title' => 'Parent meeting Friday',
            'body' => 'School-wide parent meeting Friday at 14:00.',
            'type' => 'event',
            'status' => 'sent',
            'sent_at' => now()->subDays(2),
            'sent_count' => $expired + $delivered,
            // Nullable FK on the schema — pass null when the test
            // doesn't have a real user to attribute to (cross-school
            // / cross-tenant scenarios). The teacher-ownership test
            // overrides this where it matters.
            'created_by' => $createdBy,
            'created_at' => now()->subDays(2),
        ]);

        $rows = [];
        for ($i = 0; $i < $delivered; $i++) {
            $rows[] = $this->smsRow($schoolId, $ann->id, 'sent', null, sprintf('+25191100050%d', $i));
        }
        for ($i = 0; $i < $expired; $i++) {
            $rows[] = $this->smsRow(
                $schoolId, $ann->id, 'skipped',
                'Message expired before delivery — past its freshness window',
                sprintf('+25191100060%d', $i),
            );
        }
        TenantContext::runWithout(fn () => SmsMessage::insert($rows));

        return $ann;
    }

    private function smsRow(string $schoolId, string $relatedId, string $status, ?string $errorMessage, string $phone): array
    {
        return [
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'recipient_name' => 'P',
            'recipient_phone' => $phone,
            'body' => 'School-wide parent meeting Friday at 14:00.',
            'type' => 'announce',
            'status' => $status,
            'related_id' => $relatedId,
            'error_message' => $errorMessage,
            'scheduled_for' => null,
            'sent_at' => $status === 'sent' ? now() : null,
            'created_at' => now()->subDays(2),
        ];
    }

    public function test_index_renders_expired_badge_and_follow_up_link_when_rows_expired(): void
    {
        $ctx = $this->actingAsPrincipal();
        $ann = $this->announcementWithExpiredSms($ctx['school']->id, $ctx['user']->id, expired: 2);

        $response = $this->get('/announcements')->assertOk();

        // CTA goes to /announcements/new?follow_up=<id> so the composer
        // can pre-fill from the source. URL is locale-independent.
        $response->assertSee('follow_up='.$ann->id, escape: false);
        // Drill-through to the SMS log narrowed to the expired subset.
        $response->assertSee('reason=expired', escape: false);
    }

    public function test_index_does_not_render_expired_badge_when_no_rows_expired(): void
    {
        $ctx = $this->actingAsPrincipal();
        $this->announcementWithExpiredSms($ctx['school']->id, $ctx['user']->id, expired: 0, delivered: 3);

        $this->get('/announcements')->assertOk()
            ->assertDontSee('expired')
            ->assertDontSee('Send follow-up');
    }

    public function test_compose_form_pre_fills_with_source_body_and_title_via_follow_up(): void
    {
        $ctx = $this->actingAsPrincipal();
        $source = $this->announcementWithExpiredSms($ctx['school']->id, $ctx['user']->id, expired: 2);

        $response = $this->get('/announcements/new?follow_up='.$source->id)->assertOk();

        // The "Following up on …" notice references the source's title.
        $response->assertSee($source->title);
        // Source body is flashed into the form via flashInput, so the
        // standard old('body') chain renders it. The Blade falls back
        // to old() before any draft-driven $editing pre-fill.
        $response->assertSee('School-wide parent meeting Friday at 14:00.');
        // Drill-through to who missed it.
        $response->assertSee('reason=expired', escape: false);
    }

    public function test_compose_form_ignores_follow_up_for_other_school(): void
    {
        // A crafted ?follow_up=<id> from another school must not leak
        // that school's content. Controller validates school_id; if it
        // doesn't match, the source is dropped silently and the form
        // opens fresh.
        $ctx = $this->actingAsPrincipal();
        $foreignSchoolId = (string) Str::uuid();
        School::create([
            'id' => $foreignSchoolId,
            'name' => 'Other',
            'phone' => '0911000999',
            'license_number' => 'L2',
            'region' => 'Addis Ababa',
            'city' => 'Addis',
            'kyc_status' => 'verified',
            'plan' => 'school',
            'current_period_end' => now()->addMonths(3),
        ]);
        $foreign = $this->announcementWithExpiredSms($foreignSchoolId, null);

        $response = $this->get('/announcements/new?follow_up='.$foreign->id)->assertOk();

        // The foreign body must NOT appear in the principal's compose form.
        $response->assertDontSee('School-wide parent meeting Friday at 14:00.');
    }

    public function test_teacher_cannot_follow_up_on_another_users_announcement(): void
    {
        // Teachers can follow up on their own broadcasts only — same
        // ownership pattern as cancelScheduled. A broadcast created by
        // someone else in the same school → composer opens fresh, no
        // pre-fill leak. The principal-only path (broader access) is
        // covered by the pre_fills test above.
        $teacherCtx = $this->actingAsTeacher();
        $foreignToTeacher = $this->announcementWithExpiredSms(
            $teacherCtx['school']->id,
            null, // created_by some other user; teacher didn't author it
        );

        $response = $this->get('/announcements/new?follow_up='.$foreignToTeacher->id);
        // Form still renders; pre-fill is silently dropped because the
        // teacher isn't the source's author.
        $response->assertOk()->assertDontSee('School-wide parent meeting Friday at 14:00.');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\School;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The per-announcement delivery record: a CSV of every parent a sent
 * announcement was addressed to, with the text, status and time. It is
 * the school's own copy of who was told what and when, so it has to hold
 * exactly that announcement's rows, open in Excel with Amharic intact,
 * and stay out of reach of staff who may not see parent phone numbers.
 */
class AnnouncementDeliveryRecordTest extends TestCase
{
    use RefreshDatabase;

    private function sentAnnouncement(string $schoolId, string $createdBy, string $title = 'Fee change 2020'): Announcement
    {
        return Announcement::create([
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'class_id' => null,
            'title' => $title,
            'body' => 'Fees change from Meskerem',
            'type' => 'general',
            'status' => 'sent',
            'sent_at' => now(),
            'sent_count' => 2,
            'created_by' => $createdBy,
            'created_at' => now(),
        ]);
    }

    private function smsRow(string $schoolId, string $relatedId, string $name, string $phone, string $status, string $body): array
    {
        return [
            'id' => (string) Str::uuid(),
            'school_id' => $schoolId,
            'recipient_name' => $name,
            'recipient_phone' => $phone,
            'body' => $body,
            'type' => 'announce',
            'status' => $status,
            'related_id' => $relatedId,
            'error_message' => $status === 'failed' ? 'Invalid number' : null,
            'sent_at' => $status === 'failed' ? null : now(),
            'created_at' => now(),
        ];
    }

    public function test_principal_downloads_every_recipient_of_that_announcement(): void
    {
        $ctx = $this->actingAsPrincipal();
        $ann = $this->sentAnnouncement($ctx['school']->id, $ctx['user']->id);
        $other = $this->sentAnnouncement($ctx['school']->id, $ctx['user']->id, 'Sports day');

        TenantContext::runWithout(fn () => SmsMessage::insert([
            $this->smsRow($ctx['school']->id, $ann->id, 'አበበ በቀለ', '0911000111', 'delivered', 'የክፍያ ለውጥ ከመስከረም'),
            $this->smsRow($ctx['school']->id, $ann->id, '=HYPERLINK("x")', '0911000222', 'failed', 'Fees change'),
            $this->smsRow($ctx['school']->id, $other->id, 'Not in this record', '0911000333', 'sent', 'Sports day'),
        ]));

        $res = $this->get('/announcements/'.$ann->id.'/delivery-record');
        $res->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('fee-change-2020.csv', $res->headers->get('Content-Disposition'));

        $csv = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'BOM so Excel reads Amharic as UTF-8');
        $this->assertStringContainsString('አበበ በቀለ', $csv);
        $this->assertStringContainsString('የክፍያ ለውጥ ከመስከረም', $csv);
        $this->assertStringContainsString('0911 000 222', $csv);
        $this->assertStringContainsString('Invalid number', $csv);
        $this->assertStringNotContainsString('Not in this record', $csv);
        // A typed name that starts with "=" must not run as a formula.
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    public function test_teacher_gets_only_their_own_announcement(): void
    {
        $ctx = $this->actingAsTeacher();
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

        $foreign = $this->sentAnnouncement($ctx['school']->id, $other->id);
        $this->get('/announcements/'.$foreign->id.'/delivery-record')->assertForbidden();

        $own = $this->sentAnnouncement($ctx['school']->id, $ctx['user']->id);
        $this->get('/announcements/'.$own->id.'/delivery-record')->assertOk();
    }

    public function test_another_schools_announcement_is_not_found(): void
    {
        $ctx = $this->actingAsPrincipal();
        $foreignSchool = School::create(['id' => (string) Str::uuid(), 'name' => 'Other School', 'phone' => '0911000999']);
        $foreign = TenantContext::runWithout(fn () => $this->sentAnnouncement($foreignSchool->id, $ctx['user']->id));

        $this->get('/announcements/'.$foreign->id.'/delivery-record')->assertNotFound();
    }
}

<?php

namespace Tests\Feature;

use App\Sms\Segments;
use App\Sms\Subjects;
use App\Sms\Templates;
use Tests\TestCase;

/**
 * Smoke tests for the SMS render path. These don't touch the DB or the
 * gateway — they verify that every template renders for both languages
 * without throwing, and that subject localization works.
 */
class SmsTemplatesTest extends TestCase
{
    public function test_every_template_renders_in_both_languages(): void
    {
        $vars = [
            // union of every variable used by every template
            'childName' => 'Liya Tadesse',
            'schoolName' => 'Bole Primary School',
            'schoolPhone' => '0911000111',
            'days' => 3,
            'subject' => 'Mathematics',
            'score' => 85,
            'maxScore' => 100,
            'classAvg' => 78,
            'classAvgSuffix' => ' Class avg: 78.',
            'termSuffix' => ' (Term 1)',
            'amount' => 500,
            'title' => 'Parent meeting',
            'date' => '2026-04-25',
            'time' => '09:00',
            'reason' => 'Holiday',
            'body' => 'Please attend.',
            'name' => 'Hiwot',
            'code' => 'ABC123',
            'entries' => 'Math 78/100, English 85/100',
            'averagePct' => 82,
            'message' => 'Was disruptive in class today.',
            'teacherName' => 'Almaz Bekele',
            'senderName' => 'Almaz Bekele',
            'senderRole' => 'teacher',
            'principalName' => 'Hiwot Tadesse',
            'phone' => '0911000222',
            // phone_otp template
            'what' => 'phone number',
            'supportPhone' => '+251911000000',
            // account_changed template
        ];

        foreach (Templates::all() as $id) {
            foreach (['am', 'en'] as $lang) {
                $body = Templates::render($id, $vars, $lang);
                $this->assertIsString($body);
                $this->assertNotEmpty($body, "Template {$id}/{$lang} rendered empty");
            }
        }
    }

    public function test_subject_localization(): void
    {
        $this->assertSame('ሒሳብ', Subjects::localize('Mathematics', 'am'));
        $this->assertSame('Mathematics', Subjects::localize('Mathematics', 'en'));
        $this->assertSame('Custom subject', Subjects::localize('Custom subject', 'am'),
            'Unknown subjects should pass through untouched');
    }

    /**
     * A second segment doubles what a message costs, so every template is
     * worded to fit one with typical names, on the shared platform sender
     * (school name signed at the end). Free text can still run longer;
     * this guards the fixed wording.
     */
    public function test_every_template_fits_one_segment_with_typical_values(): void
    {
        $am = [
            'childName' => 'ሩት ተስፋዬ', 'schoolName' => 'Bole Primary School', 'schoolPhone' => '0911223344',
            'days' => 3, 'score' => 76, 'maxScore' => 100, 'subject' => 'ሒሳብ',
            'classAvgSuffix' => ' የክፍል አማካኝ 72።', 'termSuffix' => '', 'entries' => 'ሒሳብ 76/100, እንግሊዝኛ 81/100',
            'averagePct' => 78, 'periods' => 'ጥቅምት 2019', 'total' => '3,500', 'note' => '',
            'title' => 'የወላጆች ስብሰባ', 'date' => '2026-11-05', 'time' => '09:00', 'reason' => 'የዓድዋ በዓል',
            'body' => 'ነገ ትምህርት የለም', 'name' => 'ሂወት', 'code' => '123456', 'what' => 'ስልክ',
            'supportPhone' => '0911000111', 'message' => 'ዛሬ የቤት ስራ አልሰራም', 'teacherName' => 'አበበ',
            'senderName' => 'አበበ', 'senderRole' => 'teacher',
        ];
        $en = array_merge($am, [
            'childName' => 'Ruth Tesfaye', 'subject' => 'Math', 'classAvgSuffix' => ' Class avg: 72.',
            'entries' => 'Math 76/100, English 81/100', 'periods' => 'Tikimt 2019', 'title' => 'Parent meeting',
            'reason' => 'Adwa Day', 'body' => 'No school tomorrow', 'name' => 'Hiwot', 'what' => 'phone',
            'message' => 'Homework not done today', 'teacherName' => 'Abebe', 'senderName' => 'Abebe',
        ]);

        foreach (Templates::all() as $id) {
            foreach (['am' => $am, 'en' => $en] as $lang => $vars) {
                $body = Templates::render($id, $vars, $lang);
                $this->assertSame(1, Segments::count($body), "{$id} ({$lang}) is more than one segment: {$body}");
            }
            $this->assertTrue(Segments::isGsm7(Templates::render($id, $en, 'en')), "{$id} (en) is not GSM-7");
        }
    }

    public function test_school_name_is_left_off_when_the_school_has_its_own_sender(): void
    {
        $vars = ['childName' => 'Liya', 'schoolName' => 'Bole Primary School', 'schoolPhone' => '0911223344'];

        $this->assertStringContainsString('Bole Primary School', Templates::render('absent_alert', $vars, 'am'));
        $this->assertStringNotContainsString(
            'Bole Primary School',
            Templates::render('absent_alert', $vars + ['signSchool' => false], 'am'),
        );
    }
}

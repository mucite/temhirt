<?php

namespace Tests\Feature;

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
}

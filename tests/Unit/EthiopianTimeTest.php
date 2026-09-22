<?php

namespace Tests\Unit;

use App\Sms\Templates;
use App\Support\EthiopianTime;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Amharic readers count hours from dawn. A wrong conversion here tells a
 * parent to arrive six hours early or late, so every boundary is pinned.
 */
class EthiopianTimeTest extends TestCase
{
    public static function clock(): array
    {
        return [
            'dawn, start of the SMS window' => ['06:00', 'ጠዋት 12:00'],
            'first morning hour' => ['07:00', 'ጠዋት 1:00'],
            'mid-morning event' => ['09:30', 'ጠዋት 3:30'],
            'last morning minute' => ['11:59', 'ጠዋት 5:59'],
            'noon' => ['12:00', 'ከቀኑ 6:00'],
            'grade release' => ['17:00', 'ከቀኑ 11:00'],
            'dusk' => ['18:00', 'ምሽት 12:00'],
            'last minute before ማታ' => ['20:59', 'ምሽት 2:59'],
            'end of the SMS window' => ['21:00', 'ማታ 3:00'],
            'late night' => ['23:00', 'ማታ 5:00'],
            'midnight' => ['00:00', 'ሌሊት 6:00'],
            'before dawn' => ['05:45', 'ሌሊት 11:45'],
        ];
    }

    #[DataProvider('clock')]
    public function test_amharic_uses_the_ethiopian_clock(string $h24, string $expected): void
    {
        $this->assertSame($expected, EthiopianTime::format($h24, 'am'));
    }

    public function test_english_keeps_the_24_hour_clock(): void
    {
        $this->assertSame('09:00', EthiopianTime::format('9:00', 'en'));
        $this->assertSame('21:05', EthiopianTime::format('21:05', 'en'));
    }

    public function test_datetimes_are_read_in_addis_time_not_utc(): void
    {
        // 06:00 UTC is 09:00 in Addis — ጠዋት 3:00, not ጠዋት 12:00.
        $utc = CarbonImmutable::parse('2026-09-22 06:00:00', 'UTC');

        $this->assertSame('ጠዋት 3:00', EthiopianTime::format($utc, 'am'));
        $this->assertSame('09:00', EthiopianTime::format($utc, 'en'));
    }

    public function test_event_sms_tells_amharic_parents_the_ethiopian_time(): void
    {
        $vars = ['title' => 'የወላጆች ስብሰባ', 'date' => '2026-09-26', 'time' => '09:00', 'schoolName' => 'Bole Primary'];

        $am = Templates::render('announce_event', $vars, 'am');
        $this->assertStringContainsString('ጠዋት 3:00 ይካሄዳል', $am);
        $this->assertStringNotContainsString('09:00', $am);

        $this->assertStringContainsString('at 09:00', Templates::render('announce_event', $vars, 'en'));
    }

    public function test_ec_date_time_uses_the_ethiopian_clock_in_amharic(): void
    {
        $at = CarbonImmutable::parse('2026-09-22 14:30:00', 'UTC'); // 17:30 Addis

        $this->assertStringEndsWith('ከቀኑ 11:30', ec_date($at, 'date_time', 'am'));
        $this->assertStringEndsWith('17:30', ec_date($at, 'date_time', 'en'));
    }
}

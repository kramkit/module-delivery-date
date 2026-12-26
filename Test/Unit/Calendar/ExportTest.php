<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Calendar;

use KramKit\DeliveryDate\Model\Calendar\Export;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class ExportTest extends TestCase
{
    private const ORDER = [
        'entity_id' => 9, 'increment_id' => 'A-42', 'kramkit_delivery_revision' => 2,
        'kramkit_delivery_slot' => '09:00-12:00', 'kramkit_delivery_date' => '2028-02-29',
        'kramkit_delivery_timezone' => 'America/New_York', 'kramkit_delivery_note' => 'Private information',
    ];

    public function testAllDayBookingAndWindowArePortableWithoutPrivateInformation(): void
    {
        $content = (new Export())->content([
            self::ORDER, ['entity_id' => 10, 'kramkit_delivery_slot' => null] + self::ORDER,
        ], 'example.com');
        self::assertStringContainsString("UID:delivery-9@example.com\r\n", $content);
        self::assertStringContainsString("SEQUENCE:2\r\nDTSTART:20280229T140000Z\r\nDTEND:20280229T170000Z", $content);
        self::assertStringContainsString("DTSTART;VALUE=DATE:20280229\r\nDTEND;VALUE=DATE:20280301", $content);
        self::assertStringNotContainsString('Private information', $content);
        self::assertStringEndsWith("END:VCALENDAR\r\n", $content);
    }

    public function testEscapesTextAndFoldsAtUtf8Boundaries(): void
    {
        $order = ['increment_id' => str_repeat('東京', 25) . ",;\r\nATTENDEE:extra"] + self::ORDER;
        $content = (new Export())->content([$order], "example.com\r\nX:bad");
        foreach (explode("\r\n", $content) as $line) {
            self::assertLessThanOrEqual(75, strlen($line));
            self::assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        self::assertStringNotContainsString("\r\nATTENDEE:", $content);
        self::assertStringNotContainsString("\r\nX:", $content);
        self::assertStringContainsString('\,\;ATTENDEE:extra', str_replace("\r\n ", '', $content));
    }

    public function testMissingClockEndpointIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        (new Export())->content([[
            'kramkit_delivery_date' => '2027-03-14', 'kramkit_delivery_slot' => '02:30-04:00',
        ] + self::ORDER], 'example.com');
    }
}

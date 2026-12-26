<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Reminder;

use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Utilization;
use KramKit\DeliveryDate\Model\Reminder\Code;
use KramKit\DeliveryDate\Model\Reminder\Policy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PolicyTest extends TestCase
{
    #[DataProvider('schedule')]
    public function testStoreCivilClock(string $utc, string $time, string $lead, ?string $date): void
    {
        $policy = $this->policy($time, $lead);
        self::assertSame($date, $policy->dueDate(2, strtotime($utc . ' UTC')));
    }

    public static function schedule(): iterable
    {
        yield 'before start' => ['2027-02-14 13:59:59', '09:00', '2', null];
        yield 'at start' => ['2027-02-14 14:00:00', '09:00', '2', '2027-02-16'];
        yield 'previous local year' => ['2027-01-01 01:30:00', '09:00', '1', '2027-01-01'];
        yield 'late cron next local day' => ['2027-01-01 05:00:00', '09:00', '1', null];
        yield 'spring gap' => ['2027-03-14 06:59:59', '02:30', '7', null];
        yield 'after spring gap' => ['2027-03-14 07:00:00', '02:30', '7', '2027-03-21'];
        yield 'first occurrence' => ['2027-11-07 05:30:00', '01:30', '2', '2027-11-09'];
        yield 'after clock reversal' => ['2027-11-07 06:05:00', '01:30', '2', '2027-11-09'];
        yield 'bad send time' => ['2027-01-01 20:00:00', '9:00', '2', null];
        yield 'bad lead time' => ['2027-01-01 20:00:00', '09:00', '8', null];
    }

    public function testExistingBookingsUseActualServiceWindowsInsteadOfCheckoutAvailability(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('timezone')->willReturn(new DateTimeZone('UTC'));
        $config->method('schedule')->willReturn(Schedule::fromArray([
            'weekdays' => '1,2,3,4,5', 'lead_days' => 7, 'horizon' => 20, 'cutoff' => '',
            'day_limit' => 1, 'blackouts' => '2027-01-06', 'slots' => '09:00-12:00|1',
            'special_dates' => "2027-01-03|6|08:30-10:00@2,10:00-12:00@4\n2027-01-07|2|date-only",
        ]));
        $policy = new Policy($config, new Utilization());
        self::assertSame(['08:30-10:00', '10:00-12:00'], $policy->windows(2, '2027-01-03'));
        self::assertSame(['09:00-12:00'], $policy->windows(2, '2027-01-04'));
        self::assertSame([], $policy->windows(2, '2027-01-06'));
        self::assertSame([''], $policy->windows(2, '2027-01-07'));
        self::assertSame([], $policy->windows(2, '2027-01-09'));
    }

    public function testReminderCodeOnlyCarriesOnePurpose(): void
    {
        $code = Code::issue();
        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{5}(?:-[0-9A-HJKMNP-TV-Z]{5}){3}$/D', $code);
        $value = Code::normalize($code);
        self::assertSame($value, Code::normalize(strtolower(str_replace('-', ' ', $code))));
        self::assertSame($value, Code::normalize("\t$value\n"));
        self::assertNotSame($code, Code::issue());
        self::assertSame(64, strlen(Code::digest($value)));
        self::assertNotSame(Code::recipient($value, 'shopper@example.test'), Code::recipient($value, 'other@example.test'));
        self::assertNotSame(Code::digest($value), Code::recipient($value, 'shopper@example.test'));
        foreach (['', str_repeat('0', 19), str_repeat('O', 20), $value . '1', $value . '/', str_repeat(' ', 65) . $value] as $invalid) {
            self::assertNull(Code::normalize($invalid));
        }
    }

    public function testReplyDeadlineAndSnapshotBinding(): void
    {
        $policy = $this->policy();
        $row = [
            'order_id' => 8, 'store_id' => 2, 'revision' => 3, 'delivery_date' => '2027-02-14',
            'delivery_slot' => '09:00-12:00', 'timezone' => 'America/New_York',
        ];
        $order = [
            'entity_id' => '8', 'store_id' => '2', 'kramkit_delivery_revision' => '3',
            'kramkit_delivery_date' => '2027-02-14', 'kramkit_delivery_slot' => '09:00-12:00',
            'kramkit_delivery_timezone' => 'America/New_York', 'state' => 'new',
            'customer_email' => 'shopper@example.test', 'shipping_method' => 'flatrate_flatrate',
        ];
        $start = strtotime('2027-02-14 14:00 UTC');
        self::assertSame($start, $policy->start($row));
        self::assertTrue($policy->eligible($row, $order, $start - 1));
        self::assertFalse($policy->eligible($row, $order, $start));
        self::assertFalse($this->policy(enabled: false)->eligible($row, $order, $start - 1));
        self::assertFalse($policy->eligible($row, null, $start - 1));
        self::assertSame(strtotime('2027-02-14 05:00 UTC'), $policy->start(['delivery_slot' => null] + $row));
        self::assertNull($policy->start(['timezone' => 'UTC'] + $row));
        self::assertNull($policy->start(['delivery_date' => '2027-03-14', 'delivery_slot' => '02:30-05:00'] + $row));
        self::assertSame(strtotime('2027-11-07 05:30 UTC'), $policy->start([
            'delivery_date' => '2027-11-07', 'delivery_slot' => '01:30-05:00',
        ] + $row));
        foreach ([
            'entity_id' => 9, 'store_id' => 1, 'kramkit_delivery_revision' => 4, 'state' => 'canceled',
            'kramkit_delivery_slot' => null, 'kramkit_delivery_date' => '2027-02-18',
            'kramkit_delivery_timezone' => 'UTC', 'customer_email' => '',
        ] as $key => $value) {
            self::assertFalse($policy->eligible($row, [$key => $value] + $order, $start - 1), $key);
        }
    }

    private function policy(string $time = '09:00', string $lead = '2', bool $enabled = true): Policy
    {
        $config = $this->createStub(Config::class);
        $config->method('enabled')->willReturn(true);
        $config->method('eligible')->willReturn(true);
        $config->method('timezone')->willReturn(new DateTimeZone('America/New_York'));
        $config->method('operation')->willReturnMap([
            [2, 'reminder_days', $lead], [2, 'reminder_time', $time], [2, 'reminders', $enabled ? '1' : '0'],
        ]);
        return new Policy($config, new Utilization());
    }
}

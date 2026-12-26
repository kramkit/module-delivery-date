<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Preview;

use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Preview\BookingImpact;
use PHPUnit\Framework\TestCase;

final class BookingImpactTest extends TestCase
{
    public function testReportsNewClosuresChangedWindowsAndAdditionalExcess(): void
    {
        $saved = $this->schedule([
            'slots' => "09:00-11:00|6\n12:00-14:00",
            'day_limit' => '8',
        ]);
        $proposed = $this->schedule([
            'blackouts' => '2027-01-12',
            'slots' => "09:00-11:00|4\n13:00-15:00",
            'day_limit' => '7',
        ]);
        $counts = [
            '2027-01-13' => ['total' => 2, 'slots' => ['09:00-11:00' => 2]],
            '2027-01-12' => ['total' => 3, 'slots' => ['09:00-11:00' => 3]],
            '2027-01-11' => ['total' => 9, 'slots' => ['09:00-11:00' => 7, '12:00-14:00' => 2]],
        ];

        self::assertSame([
            ['date' => '2027-01-11', 'closed' => 0, 'changed_windows' => 2, 'daily_excess' => 1, 'window_excess' => 2],
            ['date' => '2027-01-12', 'closed' => 3, 'changed_windows' => 0, 'daily_excess' => 0, 'window_excess' => 0],
        ], (new BookingImpact())->compare($saved, $proposed, $counts, new DateTimeZone('UTC')));
    }

    public function testDetectsChangesToDateOnlyBookingsAndSkipsAlreadyClosedDates(): void
    {
        $saved = $this->schedule(['blackouts' => '2027-01-12']);
        $proposed = $this->schedule([
            'slots' => '09:00-11:00||1,2',
            'horizon' => '1',
            'lead_days' => '20',
        ]);
        $counts = [
            '2027-01-11' => ['total' => 2, 'slots' => ['' => 2]],
            '2027-01-12' => ['total' => 2, 'slots' => ['' => 2]],
            '2027-01-13' => ['total' => 4, 'slots' => ['' => 4]],
        ];

        self::assertSame([
            ['date' => '2027-01-11', 'closed' => 0, 'changed_windows' => 2, 'daily_excess' => 0, 'window_excess' => 0],
            ['date' => '2027-01-13', 'closed' => 4, 'changed_windows' => 0, 'daily_excess' => 0, 'window_excess' => 0],
        ], (new BookingImpact())->compare($saved, $proposed, $counts, new DateTimeZone('UTC')));
    }

    public function testDetectsOpeningRemovalAndBlackoutAppliedToSpecialDates(): void
    {
        $saved = $this->schedule([
            'special_dates' => "2027-01-09||09:00-10:00\n2027-01-10||date-only",
        ]);
        $proposed = $this->schedule([
            'special_dates' => '2027-01-10||date-only',
            'blackouts' => '2027-01-10',
        ]);
        $counts = [
            '2027-01-09' => ['total' => 3, 'slots' => ['09:00-10:00' => 3]],
            '2027-01-10' => ['total' => 2, 'slots' => ['' => 2]],
        ];

        self::assertSame([
            ['date' => '2027-01-09', 'closed' => 3, 'changed_windows' => 0, 'daily_excess' => 0, 'window_excess' => 0],
            ['date' => '2027-01-10', 'closed' => 2, 'changed_windows' => 0, 'daily_excess' => 0, 'window_excess' => 0],
        ], (new BookingImpact())->compare($saved, $proposed, $counts, new DateTimeZone('UTC')));
    }

    public function testReportsAnnualClosuresAndWeekdayLimitChangesOnExistingBookings(): void
    {
        $saved = $this->schedule(['day_limit' => 8]);
        $proposed = $this->schedule([
            'day_limit' => 8,
            'blackouts' => '12-24..01-01',
            'weekday_limits' => '1|3',
            'special_dates' => '2027-01-11|0|date-only',
        ]);
        $counts = [
            '2027-01-01' => ['total' => 2, 'slots' => ['' => 2]],
            '2027-01-04' => ['total' => 5, 'slots' => ['' => 5]],
            '2027-01-11' => ['total' => 5, 'slots' => ['' => 5]],
        ];

        self::assertSame([
            ['date' => '2027-01-01', 'closed' => 2, 'changed_windows' => 0, 'daily_excess' => 0, 'window_excess' => 0],
            ['date' => '2027-01-04', 'closed' => 0, 'changed_windows' => 0, 'daily_excess' => 2, 'window_excess' => 0],
        ], (new BookingImpact())->compare($saved, $proposed, $counts, new DateTimeZone('UTC')));
    }

    private function schedule(array $settings): Schedule
    {
        return Schedule::fromArray($settings + [
            'weekdays' => '1,2,3,4,5',
            'blackouts' => '',
            'slots' => '',
            'lead_days' => '0',
            'horizon' => '21',
            'cutoff' => '',
            'day_limit' => '0',
        ]);
    }
}

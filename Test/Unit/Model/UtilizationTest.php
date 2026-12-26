<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Utilization;
use KramKit\DeliveryDate\Model\Workload;
use PHPUnit\Framework\TestCase;

final class UtilizationTest extends TestCase
{
    private function schedule(array $settings = []): Schedule
    {
        return Schedule::fromArray($settings + [
            'weekdays' => '1,2,3,4,5', 'lead_days' => 0, 'horizon' => 20, 'cutoff' => '',
            'day_limit' => 12, 'blackouts' => '2027-01-06', 'slots' => '09:00-12:00|3',
            'special_dates' => "2027-01-03|6|08:30-10:00@2,10:00-12:00@4\n2027-01-06|1|date-only\n2027-01-07|2|date-only",
        ]);
    }

    public function testWeekShowsSpecialHoursAndBlackoutsKeepExistingAssignmentsVisible(): void
    {
        $summary = new Utilization();
        $calendar = $this->schedule();
        $sunday = $summary->summarize($calendar, '2027-01-03', null, []);
        self::assertTrue($sunday['special']);
        self::assertTrue($sunday['open']);
        self::assertSame(6, $sunday['limit']);
        self::assertSame([2, 4], array_column($sunday['windows'], 'limit'));
        $closed = $summary->summarize($calendar, '2027-01-06', null, ['total' => 1, 'slots' => ['' => 1]]);
        self::assertFalse($closed['open']);
        self::assertFalse($closed['special']);
        self::assertTrue($closed['review']);
        self::assertNull($closed['windows']['']['limit']);
        $dateOnly = $summary->summarize($calendar, '2027-01-07', null, ['total' => 1, 'slots' => ['' => 1]]);
        self::assertTrue($dateOnly['open']);
        self::assertFalse($dateOnly['review']);
        self::assertSame(0, $dateOnly['windows']['']['limit']);
    }

    public function testOverloadedWindowWarnsEvenWithRemainingDailyCapacity(): void
    {
        $work = new Workload(new Policy("day|6|80\n*|3|35", ''), 'kgs');
        $use = ['mass' => 3 * Demand::MASS_SCALE, 'minutes' => 40];
        $counts = ['total' => 2, 'slots' => ['09:00-12:00' => 2], 'load' => $use, 'window_load' => ['09:00-12:00' => $use]];
        $day = (new Utilization())->summarize($this->schedule(), '2027-01-04', $work, $counts);
        self::assertTrue($day['review']);
        self::assertFalse($day['warning']);
        self::assertSame(50, $day['metrics']['mass']['percent']);
        self::assertSame('3', $day['metrics']['mass']['remaining']);
        self::assertSame('40', $day['metrics']['minutes']['remaining']);
        $slot = $day['windows']['09:00-12:00'];
        self::assertTrue($slot['warning']);
        self::assertFalse($slot['metrics']['mass']['over']);
        self::assertTrue($slot['metrics']['minutes']['over']);
        self::assertSame(100, $slot['metrics']['minutes']['percent']);
        self::assertSame('0', $slot['metrics']['minutes']['remaining']);
    }

    public function testUnmeasuredOrdersDoNotShowFalseHeadroom(): void
    {
        $work = new Workload(new Policy('day|6|80', ''), 'kgs');
        $counts = ['total' => 1, 'slots' => ['09:00-12:00' => 1], 'load' => ['missing' => 1]];
        $day = (new Utilization())->summarize($this->schedule(), '2027-01-04', $work, $counts);
        self::assertTrue($day['review']);
        self::assertNull($day['metrics']['mass']['remaining']);
        self::assertNull($day['metrics']['minutes']['remaining']);
    }

    public function testReportsAnnualBlackoutsClosedWeekdaysAndSkippedCivilDates(): void
    {
        $utilization = new Utilization();
        $schedule = $this->schedule(['blackouts' => '01-01', 'special_dates' => '2027-01-01||date-only']);
        $counts = ['total' => 2, 'slots' => ['' => 2]];
        $timezone = new DateTimeZone('Pacific/Apia');

        $closures = ['2027-01-01' => 'blackout', '2027-01-02' => 'closed_weekday', '2011-12-30' => 'date_missing'];
        foreach ($closures as $date => $reason) {
            $day = $utilization->summarize($schedule, $date, null, $counts, $timezone);
            self::assertFalse($day['open']);
            self::assertSame([['type' => $reason, 'used' => 2]], $utilization->conflicts($day));
        }
    }

    public function testReportsClockGapsRemovedWindowsAndDateOnlyBookingsThatNowRequireAWindow(): void
    {
        $utilization = new Utilization();
        $schedule = $this->schedule([
            'weekdays' => '7', 'slots' => "01:00-02:00|1\n02:30-03:30|2\n04:00-05:00|4",
        ]);
        $day = $utilization->summarize($schedule, '2026-03-08', null, [
            'total' => 7, 'slots' => ['' => 1, '01:00-02:00' => 2, '02:30-03:30' => 1, '05:00-06:00' => 3],
        ], new DateTimeZone('America/New_York'));

        self::assertTrue($day['open']);
        self::assertSame([
            ['type' => 'window_required', 'slot' => '', 'used' => 1],
            ['type' => 'clock_gap', 'slot' => '01:00-02:00', 'used' => 2],
            ['type' => 'stops', 'slot' => '01:00-02:00', 'used' => 2, 'limit' => 1],
            ['type' => 'clock_gap', 'slot' => '02:30-03:30', 'used' => 1],
            ['type' => 'window_removed', 'slot' => '05:00-06:00', 'used' => 3],
        ], $utilization->conflicts($day));
    }

    public function testReportsDayAndWindowOveragesAndCountsMissingMeasurementsOnce(): void
    {
        $utilization = new Utilization();
        $schedule = $this->schedule(['weekday_limits' => '1|2']);
        $work = new Workload(new Policy("day|6|95\n*|4|80", ''), 'kgs');
        $load = ['mass' => 7 * Demand::MASS_SCALE, 'minutes' => 100, 'missing' => 2];
        $day = $utilization->summarize($schedule, '2027-01-04', $work, [
            'total' => 4, 'slots' => ['09:00-12:00' => 4], 'load' => $load, 'window_load' => ['09:00-12:00' => $load],
        ]);

        self::assertEquals([
            ['type' => 'missing', 'used' => 2],
            ['type' => 'stops', 'slot' => null, 'used' => 4, 'limit' => 2],
            ['type' => 'mass', 'slot' => null, 'used' => '7', 'limit' => '6', 'unit' => __('kg')],
            ['type' => 'minutes', 'slot' => null, 'used' => '100', 'limit' => '95', 'unit' => __('min')],
            ['type' => 'stops', 'slot' => '09:00-12:00', 'used' => 4, 'limit' => 3],
            ['type' => 'mass', 'slot' => '09:00-12:00', 'used' => '7', 'limit' => '4', 'unit' => __('kg')],
            ['type' => 'minutes', 'slot' => '09:00-12:00', 'used' => '100', 'limit' => '80', 'unit' => __('min')],
        ], $utilization->conflicts($day));
    }
}

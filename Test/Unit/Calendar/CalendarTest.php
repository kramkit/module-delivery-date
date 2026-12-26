<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarTest extends TestCase
{
    public function testCutoffAdvancesWorkingDayLeadAcrossClosuresAndBlackouts(): void
    {
        $schedule = $this->schedule([
            'blackouts' => "2026-12-28..2026-12-29, 2026-12-31\n2027-01-01",
            'lead_days' => '1',
            'horizon' => '7',
            'cutoff' => '10:00',
        ]);
        $now = new DateTimeImmutable('2026-12-25 09:59:59', new DateTimeZone('Europe/Paris'));
        $before = (new Calendar())->days($schedule, $now);
        $after = (new Calendar())->days($schedule, $now->modify('+1 second'));

        self::assertSame(
            ['2026-12-25', '2026-12-26', '2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31'],
            array_column($before, 'date')
        );
        self::assertSame(
            ['lead', 'closed', 'closed', 'blackout', 'blackout', '', 'blackout'],
            array_column($before, 'reason')
        );
        self::assertSame([['id' => '', 'limit' => 0]], $before[5]['slots']);
        self::assertSame(
            ['cutoff', 'closed', 'closed', 'blackout', 'blackout', 'lead', 'blackout'],
            array_column($after, 'reason')
        );
        self::assertSame([], $after[5]['slots']);
    }

    public function testCutoffDoesNotRollLeadOnClosedOrBlackoutDays(): void
    {
        $calendar = new Calendar();
        $schedule = $this->schedule(['horizon' => 2, 'cutoff' => '10:00', 'blackouts' => '2026-12-28']);

        $sunday = $calendar->days($schedule, new DateTimeImmutable('2026-12-27 17:00 UTC'));
        $monday = $calendar->days($schedule, new DateTimeImmutable('2026-12-28 17:00 UTC'));

        self::assertSame(['closed', 'blackout'], array_column($sunday, 'reason'));
        self::assertSame(['blackout', ''], array_column($monday, 'reason'));
    }

    public function testWindowsRespectStartBoundariesCapacityAndWeekdays(): void
    {
        $schedule = $this->schedule([
            'horizon' => 6,
            'day_limit' => 5,
            'slots' => "12:00-14:00|2|1,2,4\n08:00-09:00\n09:00-12:00|1|1,2\n12:00-14:00||3",
        ]);
        $counts = [
            '2026-12-28' => ['total' => 2, 'slots' => ['12:00-14:00' => 2]],
            '2026-12-29' => ['total' => 4, 'slots' => ['09:00-12:00' => 1]],
            '2026-12-30' => ['total' => 1, 'slots' => ['12:00-14:00' => 1]],
            '2026-12-31' => ['total' => 5],
        ];
        $calendar = new Calendar();
        $now = new DateTimeImmutable('2026-12-28 09:00:00 UTC');
        $days = $calendar->days($schedule, $now, $counts);

        self::assertSame(5, $schedule->dayLimit);
        self::assertSame(['full', '', '', 'full', '', 'closed'], array_column($days, 'reason'));
        self::assertSame([], $days[0]['slots']);
        self::assertSame(
            [['id' => '08:00-09:00', 'limit' => 0], ['id' => '12:00-14:00', 'limit' => 2]],
            $days[1]['slots']
        );
        self::assertSame(
            [['id' => '08:00-09:00', 'limit' => 0], ['id' => '12:00-14:00', 'limit' => 0]],
            $days[2]['slots']
        );
        self::assertSame([], $days[3]['slots']);
        self::assertSame('elapsed', $calendar->days($schedule, $now->setTime(12, 0), $counts)[0]['reason']);
        self::assertSame(
            [['id' => '09:00-12:00', 'limit' => 1]],
            $calendar->days($schedule, $now->modify('-1 second'), $counts)[0]['slots']
        );
    }

    public function testWorkingDateWithNoWindowStillCountsTowardLead(): void
    {
        $schedule = $this->schedule(['horizon' => 3, 'lead_days' => 1, 'slots' => '09:00-12:00|0|3']);
        $days = (new Calendar())->days($schedule, new DateTimeImmutable('2026-12-28 09:00 UTC'));

        self::assertSame(['lead', 'no_slots', ''], array_column($days, 'reason'));
        self::assertSame([['id' => '09:00-12:00', 'limit' => 0]], $days[2]['slots']);
    }

    public function testStoreTimezoneAndCountsAreScopedToEachCall(): void
    {
        $calendar = new Calendar();
        $schedule = $this->schedule(['horizon' => 1, 'day_limit' => '1']);
        $instant = new DateTimeImmutable('2026-12-28 23:30 UTC');
        $counts = ['2026-12-29' => ['total' => 1]];

        self::assertSame(
            [['date' => '2026-12-29', 'reason' => 'full', 'slots' => []]],
            $calendar->days($schedule, $instant->setTimezone(new DateTimeZone('Asia/Tokyo')), $counts)
        );
        self::assertSame(
            [['date' => '2026-12-28', 'reason' => '', 'slots' => [['id' => '', 'limit' => 0]]]],
            $calendar->days($schedule, $instant->setTimezone(new DateTimeZone('America/New_York')), $counts)
        );
        self::assertSame(
            '',
            $calendar->days($schedule, $instant->setTimezone(new DateTimeZone('Asia/Tokyo')))[0]['reason']
        );
    }

    public function testMissingClockTimesRemoveWindowsAndAdvanceCutoffToTheTransition(): void
    {
        $schedule = $this->schedule([
            'weekdays' => '7',
            'horizon' => 1,
            'cutoff' => '02:30',
            'slots' => "01:30-02:00\n02:15-03:00\n03:00-04:00\n04:00-05:00",
        ]);
        $now = (new DateTimeImmutable('2026-03-08 06:59:59 UTC'))->setTimezone(new DateTimeZone('America/New_York'));
        $calendar = new Calendar();

        self::assertSame(
            ['03:00-04:00', '04:00-05:00'],
            array_column($calendar->days($schedule, $now)[0]['slots'], 'id')
        );
        self::assertSame(
            'cutoff',
            $calendar->days($schedule, $now->setTimestamp($now->getTimestamp() + 1))[0]['reason']
        );
    }

    public function testRepeatedClockTimesUseTheirFirstOccurrence(): void
    {
        $settings = ['weekdays' => '7', 'horizon' => 1, 'slots' => '01:15-01:45'];
        $first = (new DateTimeImmutable('2026-11-01 05:00 UTC'))->setTimezone(new DateTimeZone('America/New_York'));
        $second = $first->setTimestamp($first->getTimestamp() + 3600);
        $calendar = new Calendar();

        self::assertSame('', $calendar->days($this->schedule($settings), $first)[0]['reason']);
        self::assertSame('elapsed', $calendar->days($this->schedule($settings), $second)[0]['reason']);
        self::assertSame(
            'cutoff',
            $calendar->days($this->schedule($settings + ['cutoff' => '01:30']), $second)[0]['reason']
        );
    }

    public function testSkippedCivilDateIsClosedAndDoesNotCountTowardLead(): void
    {
        $schedule = $this->schedule(['horizon' => 3, 'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 1]);
        $now = new DateTimeImmutable('2011-12-29 09:00:00', new DateTimeZone('Pacific/Apia'));
        $days = (new Calendar())->days($schedule, $now);

        self::assertSame(['2011-12-29', '2011-12-30', '2011-12-31'], array_column($days, 'date'));
        self::assertSame(['lead', 'closed', ''], array_column($days, 'reason'));
    }

    public function testMaximumHorizonIncludesTodayAndReturnsAllDatesEvenWhenLeadIsLonger(): void
    {
        $schedule = $this->schedule(['horizon' => 90, 'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 90]);
        $now = new DateTimeImmutable('2026-12-29 09:00:00 +05:45');
        $days = (new Calendar())->days($schedule, $now);

        self::assertCount(90, $days);
        self::assertSame('2026-12-29', $days[0]['date']);
        self::assertSame('2027-03-28', $days[89]['date']);
        self::assertSame(['lead'], array_values(array_unique(array_column($days, 'reason'))));
    }

    public function testTargetIterationMatchesTheCalendarAcrossTheFullHorizon(): void
    {
        $schedule = $this->schedule([
            'blackouts' => '2026-12-28',
            'special_dates' => "2026-12-26||date-only\n2027-01-01|0|09:00-10:00@1,11:00-12:00",
            'weekday_limits' => '3|2',
            'slots' => '09:00-10:00|1',
            'lead_days' => 1,
            'horizon' => 90,
            'cutoff' => '10:00',
        ])->restrict(0, [1, 3, 5, 6], ['09:00', '11:00']);
        $now = new DateTimeImmutable('2026-12-25 10:00 Europe/Paris');
        $counts = [
            '2026-12-30' => ['total' => 2],
            '2027-01-01' => ['total' => 10, 'slots' => ['09:00-10:00' => 1]],
            '2027-03-24' => ['slots' => ['09:00-10:00' => 1]],
        ];
        $calendar = new Calendar();
        $days = $calendar->days($schedule, $now, $counts);

        self::assertSame(
            ['cutoff', 'lead', 'closed', 'blackout', 'route', 'full', 'route', ''],
            array_slice(array_column($days, 'reason'), 0, 8)
        );
        self::assertSame([['id' => '11:00-12:00', 'limit' => 0]], $days[7]['slots']);
        self::assertSame(['date' => '2027-03-24', 'reason' => 'full', 'slots' => []], $days[89]);

        foreach ($days as $day) {
            $date = $day['date'];
            $targetCounts = array_intersect_key($counts, [$date => true]);
            self::assertSame([$day], iterator_to_array($calendar->iterate($schedule, $now, $targetCounts, $date)));
        }
        foreach (['2026-12-24', '2027-03-25', '2027-02-29', '2027-1-01', ''] as $date) {
            self::assertSame([], iterator_to_array($calendar->iterate($schedule, $now, $counts, $date)));
        }
    }

    public function testTargetIterationResolvesMissingTimesOnAFutureDate(): void
    {
        $schedule = $this->schedule([
            'weekdays' => '1,2,3,4,5,6,7',
            'horizon' => 4,
            'slots' => "01:30-02:00\n02:15-03:00\n03:00-04:00",
        ]);
        $now = new DateTimeImmutable('2026-03-07 10:00 America/New_York');
        $calendar = new Calendar();
        $days = $calendar->days($schedule, $now);
        $day = [
            'date' => '2026-03-08',
            'reason' => '',
            'slots' => [['id' => '03:00-04:00', 'limit' => 0]],
        ];

        self::assertSame($day, $days[1]);
        self::assertSame([$day], iterator_to_array($calendar->iterate($schedule, $now, onlyDate: $day['date'])));
        self::assertSame(['01:30-02:00', '02:15-03:00', '03:00-04:00'], array_column($days[2]['slots'], 'id'));
    }

    public function testTargetIterationDoesNotCountASkippedDateTowardLead(): void
    {
        $schedule = $this->schedule(['horizon' => 4, 'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 2]);
        $now = new DateTimeImmutable('2011-12-29 09:00 Pacific/Apia');
        $calendar = new Calendar();

        foreach (['2011-12-30' => 'closed', '2011-12-31' => 'lead', '2012-01-01' => ''] as $date => $reason) {
            $days = iterator_to_array($calendar->iterate($schedule, $now, onlyDate: $date));
            self::assertSame([$date], array_column($days, 'date'));
            self::assertSame([$reason], array_column($days, 'reason'));
        }
    }

    public function testSpecialDatesCanOpenWeekendsAndOverrideWindowsAndCapacity(): void
    {
        $schedule = $this->schedule([
            'horizon' => 5,
            'blackouts' => '2027-01-10',
            'day_limit' => '5',
            'slots' => '09:00-13:00|2',
            'special_dates' => "2027-01-09|1|date-only\n2027-01-10||date-only\n2027-01-11|0|10:00-11:00@1,11:00-12:00\n2027-01-12||regular",
        ]);
        $counts = [
            '2027-01-09' => ['total' => 1],
            '2027-01-11' => ['total' => 5, 'slots' => ['10:00-11:00' => 1]],
        ];
        $now = new DateTimeImmutable('2027-01-09 08:00 UTC');
        $calendar = new Calendar();
        $days = $calendar->days($schedule, $now, $counts);

        self::assertSame(['full', 'blackout', '', '', ''], array_column($days, 'reason'));
        self::assertSame([['id' => '', 'limit' => 0]], $calendar->days($schedule, $now)[0]['slots']);
        self::assertSame([['id' => '11:00-12:00', 'limit' => 0]], $days[2]['slots']);
        self::assertSame([['id' => '09:00-13:00', 'limit' => 2]], $days[3]['slots']);
        self::assertSame(5, $schedule->onDate('2027-01-12')->dayLimit);
        self::assertSame(0, $schedule->onDate('2027-01-11')->dayLimit);
        self::assertSame([6], $schedule->onDate('2027-01-09')->weekdays);
    }

    public function testSpecialOpeningCountsTowardLeadAndRetainsRouteRestrictions(): void
    {
        $schedule = $this->schedule([
            'lead_days' => 1,
            'horizon' => 4,
            'slots' => '09:00-12:00',
            'special_dates' => "2027-01-09||date-only\n2027-01-11||10:00-11:00,12:00-13:00\n2027-01-12||date-only",
        ])->restrict(0, [1, 6], ['12:00']);
        $days = (new Calendar())->days($schedule, new DateTimeImmutable('2027-01-09 08:00 UTC'));

        self::assertSame(['lead', 'closed', '', 'route'], array_column($days, 'reason'));
        self::assertSame([['id' => '12:00-13:00', 'limit' => 0]], $days[2]['slots']);
    }

    public function testDetectsCapacityConfiguredOnlyOnSpecialDates(): void
    {
        self::assertFalse($this->schedule(['special_dates' => '2027-01-09|0|date-only'])->hasLimits());
        self::assertTrue($this->schedule(['special_dates' => '2027-01-09|2|date-only'])->hasLimits());
        self::assertTrue($this->schedule(['special_dates' => '2027-01-09||10:00-11:00@2'])->restrict(1)->hasLimits());
    }

    public function testAnnualBlackoutsRepeatAcrossYearsAndRetainLeapDaySemantics(): void
    {
        $schedule = $this->schedule([
            'blackouts' => "12-24..01-02, 02-29\n06-10..06-12\n2028-07-01",
        ]);

        foreach (['2027-12-24', '2028-01-02', '2028-02-29', '2028-06-11', '2028-07-01', '2029-01-01'] as $date) {
            self::assertTrue($schedule->isBlackout($date), $date);
        }
        foreach (['2027-12-23', '2027-02-28', '2027-03-01', '2028-01-03', '2028-06-13', '2029-07-01'] as $date) {
            self::assertFalse($schedule->isBlackout($date), $date);
        }

        $range = $this->schedule(['blackouts' => '02-29..03-02']);
        self::assertFalse($range->isBlackout('2027-02-28'));
        self::assertTrue($range->isBlackout('2027-03-01'));
        self::assertTrue($range->isBlackout('2028-02-29'));
    }

    public function testAnnualBlackoutsOverrideSpecialOpeningsAndDoNotCountTowardLead(): void
    {
        $schedule = $this->schedule([
            'blackouts' => '12-26..01-03',
            'special_dates' => '2026-12-26||date-only',
            'lead_days' => 1,
            'horizon' => 11,
        ]);
        $days = array_column(
            (new Calendar())->days($schedule, new DateTimeImmutable('2026-12-26 08:00 UTC')),
            'reason',
            'date'
        );

        self::assertSame('blackout', $days['2026-12-26']);
        self::assertSame('blackout', $days['2027-01-01']);
        self::assertSame('lead', $days['2027-01-04']);
        self::assertSame('', $days['2027-01-05']);
    }

    public function testStopLimitsApplyWeeklyWithSpecialOverridesAndUnlimitedValues(): void
    {
        $schedule = $this->schedule([
            'day_limit' => 10,
            'weekday_limits' => "1|2\r\n2 | 0\n4|4\n6|8\n7|100000",
            'special_dates' => "2027-01-04|0|date-only\n2027-01-05|1|date-only\n2027-01-07||date-only\n2027-01-09||date-only",
        ]);
        $calendar = new Calendar();
        $counts = [
            '2027-01-04' => ['total' => 10],
            '2027-01-05' => ['total' => 1],
            '2027-01-06' => ['total' => 10],
            '2027-01-07' => ['total' => 4],
            '2027-01-09' => ['total' => 8],
            '2027-01-11' => ['total' => 2],
            '2027-01-12' => ['total' => 100],
        ];
        $days = array_column(
            $calendar->days($schedule, new DateTimeImmutable('2027-01-04 08:00 UTC'), $counts),
            'reason',
            'date'
        );

        self::assertSame('', $days['2027-01-04']);
        self::assertSame('full', $days['2027-01-05']);
        self::assertSame('full', $days['2027-01-06']);
        self::assertSame('full', $days['2027-01-07']);
        self::assertSame('full', $days['2027-01-09']);
        self::assertSame('full', $days['2027-01-11']);
        self::assertSame('', $days['2027-01-12']);
        self::assertSame(100000, $schedule->onDate('2027-01-10')->dayLimit);
    }

    public function testWeekdayLimitsSurviveRestrictionsAndDateResolutionIsIdempotent(): void
    {
        $schedule = $this->schedule(['weekday_limits' => '1|2'])->restrict(1, [0], ['!'], 600);
        $date = '2027-01-04';
        $daily = $schedule->onDate($date);

        self::assertTrue($schedule->hasLimits());
        self::assertFalse($this->schedule(['weekday_limits' => '1|0'])->hasLimits());
        self::assertSame($daily, $daily->onDate($date));
        self::assertSame(2, $daily->dayLimit);
        self::assertSame(1, $daily->leadDays);
        self::assertSame([0], $daily->deliveryDays);
        self::assertSame(['!'], $daily->windowStarts);
        self::assertSame(600, $daily->cutoff);
    }

    #[DataProvider('invalidSettings')]
    public function testRejectsInvalidSettings(array $settings): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->schedule($settings);
    }

    public static function invalidSettings(): array
    {
        return [
            'weekday type' => [['weekdays' => [1, 2]]],
            'weekday range' => [['weekdays' => '0,1']],
            'empty weekday' => [['weekdays' => '1,,2']],
            'duplicate weekday' => [['weekdays' => '1,1']],
            'negative lead' => [['lead_days' => -1]],
            'excessive lead' => [['lead_days' => 91]],
            'nonnumeric horizon' => [['horizon' => '10days']],
            'empty horizon' => [['horizon' => 0]],
            'overlong horizon' => [['horizon' => 91]],
            'decimal capacity' => [['day_limit' => 1.0]],
            'excessive day capacity' => [['day_limit' => 100001]],
            'invalid cutoff' => [['cutoff' => '24:00']],
            'unpadded cutoff' => [['cutoff' => '9:00']],
            'date rollover' => [['blackouts' => '2026-02-29']],
            'invalid date format' => [['blackouts' => '2026-2-03']],
            'reversed date range' => [['blackouts' => '2026-03-02..2026-03-01']],
            'three range endpoints' => [['blackouts' => '2026-03-01..2026-03-02..2026-03-03']],
            'empty blackout entry' => [['blackouts' => '2026-03-01,,2026-03-03']],
            'invalid annual leap day' => [['blackouts' => '02-30']],
            'invalid annual month' => [['blackouts' => '13-01']],
            'mixed range endpoints' => [['blackouts' => '2026-12-24..01-02']],
            'weekday limit input type' => [['weekday_limits' => ['1|2']]],
            'weekday limit out of bounds' => [['weekday_limits' => '7|100001']],
            'negative weekday limit' => [['weekday_limits' => '1|-1']],
            'blank weekday limit' => [['weekday_limits' => '7|']],
            'extra weekday limit field' => [['weekday_limits' => '1|2|3']],
            'invalid weekday limit day' => [['weekday_limits' => '8|2']],
            'duplicate weekday limit' => [['weekday_limits' => "1|0\n1|5"]],
            'overnight window' => [['slots' => '23:00-06:00']],
            'zero-length window' => [['slots' => '08:00-08:00']],
            'invalid window minute' => [['slots' => '08:60-12:00']],
            'extra slot field' => [['slots' => '08:00-12:00|3|1|x']],
            'invalid slot weekday' => [['slots' => '08:00-12:00||8']],
            'negative slot capacity' => [['slots' => '08:00-12:00|-1']],
            'overflow slot capacity' => [['slots' => '08:00-12:00|' . PHP_INT_MAX . '0']],
            'overlap on a working weekday' => [['slots' => "08:00-12:00|2|1,2\n09:00-13:00|3|2,3"]],
            'duplicate effective slot' => [['slots' => "08:00-12:00\n08:00-12:00|3|2"]],
            'special date input type' => [['special_dates' => ['2027-01-09||date-only']]],
            'oversize special date input' => [['special_dates' => str_repeat(' ', 65536)]],
            'invalid special date' => [['special_dates' => '2027-02-29||date-only']],
            'duplicate special date' => [['special_dates' => "2027-01-09||date-only\r\n2027-01-09||regular"]],
            'missing timetable mode' => [['special_dates' => '2027-01-09|2|']],
            'extra special date field' => [['special_dates' => '2027-01-09|0|date-only|2']],
            'special daily capacity' => [['special_dates' => '2027-01-09|100001|date-only']],
            'special window capacity' => [['special_dates' => '2027-01-09||09:00-12:00@100001']],
            'missing special window capacity' => [['special_dates' => '2027-01-09||09:00-12:00@']],
            'overnight special window' => [['special_dates' => '2027-01-09||21:00-01:00']],
            'overlapping special windows' => [['special_dates' => '2027-01-09||12:00-14:00,09:00-13:00@2']],
            'overlap activated by regular special date' => [[
                'slots' => "09:00-12:00|2|6\n11:00-14:00|2|6",
                'special_dates' => '2027-01-09||regular',
            ]],
        ];
    }

    private function schedule(array $settings): Schedule
    {
        return Schedule::fromArray($settings + [
            'weekdays' => '1,2,3,4,5',
            'blackouts' => '',
            'slots' => '',
            'lead_days' => 0,
            'horizon' => 14,
            'cutoff' => '',
            'day_limit' => 0,
        ]);
    }
}

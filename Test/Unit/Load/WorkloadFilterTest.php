<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Load;

use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Workload;
use PHPUnit\Framework\TestCase;

final class WorkloadFilterTest extends TestCase
{
    public function testSingleDayUsesItsOwnLoadSnapshotAndWeekdayOverrides(): void
    {
        $policy = new Policy("day|10|60\nday|10|30|2\n*|5|20\n09:00-12:00||0|1", '');
        $workload = new Workload($policy, 'kgs', new Demand(2 * Demand::MASS_SCALE, 15));
        $morning = ['id' => '09:00-12:00', 'limit' => 2];
        $afternoon = ['id' => '14:00-17:00', 'limit' => 4];
        $dateOnly = ['id' => '', 'limit' => 0];
        $days = [
            ['date' => '2027-01-04', 'reason' => '', 'slots' => [$morning, $afternoon]],
            ['date' => '2027-01-05', 'reason' => '', 'slots' => [$morning, $afternoon]],
            ['date' => '2027-01-06', 'reason' => '', 'slots' => [$morning, $afternoon]],
            ['date' => '2027-01-07', 'reason' => '', 'slots' => [$dateOnly]],
            ['date' => '2027-01-08', 'reason' => 'closed', 'slots' => []],
        ];
        $counts = [
            '2027-01-04' => ['window_load' => [
                '09:00-12:00' => ['missing' => 1],
                '14:00-17:00' => ['minutes' => 6],
            ]],
            '2027-01-05' => ['load' => ['minutes' => 16]],
            '2027-01-06' => ['window_load' => [
                '09:00-12:00' => ['mass' => 4 * Demand::MASS_SCALE],
                '14:00-17:00' => ['missing' => 1],
            ]],
            '2027-01-07' => ['window_load' => ['' => ['missing' => 1]]],
            '2027-01-08' => ['load' => ['missing' => 1]],
        ];
        $expected = [
            ['date' => '2027-01-04', 'reason' => '', 'slots' => [$morning]],
            ['date' => '2027-01-05', 'reason' => 'handling', 'slots' => []],
            ['date' => '2027-01-06', 'reason' => 'capacity_review', 'slots' => []],
            $days[3],
            $days[4],
        ];

        self::assertSame($expected, $workload->filter($days, $counts));
        foreach ($days as $index => $day) {
            self::assertSame($expected[$index], $workload->filterDay($day, $counts));
        }
        self::assertSame($days, $workload->filter($days, []));
        self::assertSame($expected, $workload->filter($days, $counts));
    }
}

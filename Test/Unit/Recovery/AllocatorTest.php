<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Recovery;

use DateTimeImmutable;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Recovery\Allocator;
use KramKit\DeliveryDate\Model\Workload;
use PHPUnit\Framework\TestCase;

final class AllocatorTest extends TestCase
{
    private const TUESDAY = '2026-12-22';
    private const WEDNESDAY = '2026-12-23';
    private const THURSDAY = '2026-12-24';
    private const MORNING = '08:00-09:00';
    private const MIDDAY = '12:00-13:00';
    private const AFTERNOON = '15:00-16:00';

    public function testDateOnlyStopsUseExistingCountsAndExactCapacity(): void
    {
        $request = $this->request($this->schedule(['day_limit' => 2]));
        $counts = [self::TUESDAY => ['total' => 1, 'slots' => ['' => 1]]];

        self::assertSame([
            'assignments' => [
                1 => $this->destination(self::TUESDAY),
                2 => $this->destination(self::WEDNESDAY),
                3 => $this->destination(self::WEDNESDAY),
            ],
            'issues' => [],
        ], $this->allocate([3 => $request, 2 => $request, 1 => $request], $counts));

        self::assertSame([2 => 'capacity'], $this->allocate(
            [1 => $request, 2 => $request], $counts, through: self::TUESDAY
        )['issues']);
    }

    public function testSpecialWindowsAndDayLimitsPreemptWeeklyRules(): void
    {
        $schedule = $this->schedule([
            'weekdays' => '1,3,4',
            'weekday_limits' => '2|3',
            'slots' => self::MORNING,
            'blackouts' => self::WEDNESDAY,
            'special_dates' => self::TUESDAY . '|1|' . self::MIDDAY . '@2',
        ])->restrict(0, [2, 3, 4]);

        self::assertSame([
            'assignments' => [
                1 => $this->destination(self::TUESDAY, self::MIDDAY),
                2 => $this->destination(self::THURSDAY, self::MORNING),
            ],
            'issues' => [],
        ], $this->allocate([
            2 => $this->request($schedule),
            1 => $this->request($schedule),
        ], through: self::THURSDAY));
    }

    public function testPreferredWindowCanBeLaterThanAnAlternative(): void
    {
        $schedule = $this->schedule([
            'slots' => self::MORNING . "||2\n" . self::MIDDAY . '||3',
        ]);
        $requests = [1 => $this->request($schedule, self::MIDDAY)];

        self::assertSame(
            [1 => $this->destination(self::WEDNESDAY, self::MIDDAY)],
            $this->allocate($requests, preferSame: true)['assignments']
        );
        self::assertSame(
            [1 => $this->destination(self::TUESDAY, self::MORNING)],
            $this->allocate($requests)['assignments']
        );
    }

    public function testNoAvailabilityAccountsForCutoffLeadAndRouteBeforeCapacity(): void
    {
        $schedule = $this->schedule([
            'slots' => self::MORNING,
            'day_limit' => 1,
        ]);
        $requests = [
            1 => $this->request($schedule->restrict(0, [2], ['08:00'], 480)),
            2 => $this->request($schedule->restrict(1, [2], ['12:00'])),
            3 => $this->request($schedule->restrict(1, [2], ['08:00'], 480)),
        ];
        $occupied = [self::TUESDAY => ['total' => 1, 'slots' => [self::MORNING => 1]]];

        self::assertSame(
            [1 => 'capacity', 2 => 'no_availability', 3 => 'no_availability'],
            $this->allocate($requests, $occupied, through: self::TUESDAY)['issues']
        );
        self::assertSame(
            [1 => $this->destination(self::TUESDAY, self::MORNING)],
            $this->allocate($requests, through: self::TUESDAY)['assignments']
        );
    }

    public function testWorkloadSharesStopMassAndHandlingCapacityAcrossOrders(): void
    {
        $schedule = $this->schedule([
            'day_limit' => 4,
            'slots' => self::MORNING . "|3\n" . self::MIDDAY . '|2',
        ]);
        $policy = new Policy("day|10|18\n*|6|12", '');
        $booked = ['mass' => Demand::MASS_SCALE, 'minutes' => 7, 'missing' => 0];
        $counts = [self::TUESDAY => [
            'total' => 1, 'slots' => [self::MORNING => 1], 'load' => $booked, 'window_load' => [self::MORNING => $booked],
        ]];

        $requests = [
            1 => $this->request($schedule, workload: $this->workload($policy, 5, 5)),
            2 => $this->request($schedule, workload: $this->workload($policy, 4, 6)),
            3 => $this->request($schedule, workload: $this->workload($policy, 0, 1)),
        ];

        self::assertSame([
            'assignments' => [
                1 => $this->destination(self::TUESDAY, self::MORNING),
                2 => $this->destination(self::TUESDAY, self::MIDDAY),
                3 => $this->destination(self::WEDNESDAY, self::MORNING),
            ],
            'issues' => [],
        ], $this->allocate($requests, $counts));
    }

    public function testMissingMeasurementsBlockOnlyCapacityWithConfiguredLimits(): void
    {
        $schedule = $this->schedule(['slots' => self::MORNING . "\n" . self::MIDDAY]);
        $counts = [self::TUESDAY => [
            'total' => 1,
            'slots' => [self::MORNING => 1],
            'load' => ['missing' => 1],
            'window_load' => [self::MORNING => ['missing' => 1]],
        ]];

        $windowPolicy = new Policy('*|8|20', '');
        $dayPolicy = new Policy('day||30', '');
        $windowResult = $this->allocate([
            1 => $this->request($schedule, self::MORNING, $this->workload($windowPolicy, 1, 5)),
        ], $counts, self::TUESDAY, true);
        self::assertSame(
            ['assignments' => [1 => $this->destination(self::TUESDAY, self::MIDDAY)], 'issues' => []],
            $windowResult
        );

        $dayResult = $this->allocate([
            1 => $this->request($schedule, workload: $this->workload($dayPolicy, 1, 5)),
        ], $counts, self::TUESDAY);
        self::assertSame(['assignments' => [], 'issues' => [1 => 'capacity']], $dayResult);
    }

    public function testBacktrackingRepairsAGreedyTrapDeterministically(): void
    {
        $schedule = $this->schedule([
            'slots' => self::MORNING . "|1\n" . self::MIDDAY . "|1\n" . self::AFTERNOON . '|1',
        ]);
        $requests = [
            1 => $this->request($schedule->restrict(0, [], ['08:00', '12:00']), self::MORNING),
            2 => $this->request($schedule->restrict(0, [], ['08:00', '15:00']), self::MORNING),
            3 => $this->request($schedule->restrict(0, [], ['08:00', '15:00']), self::MORNING),
        ];
        $expected = [
            'assignments' => [
                1 => $this->destination(self::TUESDAY, self::MIDDAY),
                2 => $this->destination(self::TUESDAY, self::MORNING),
                3 => $this->destination(self::TUESDAY, self::AFTERNOON),
            ],
            'issues' => [],
        ];

        self::assertSame($expected, $this->allocate($requests, through: self::TUESDAY, preferSame: true));
        self::assertSame($expected, $this->allocate(
            array_reverse($requests, true), through: self::TUESDAY, preferSame: true
        ));
    }

    public function testBacktrackingRestoresDailyWorkloadBeforeTryingAnotherDay(): void
    {
        $schedule = $this->schedule([]);
        $policy = new Policy('day|5|5', '');
        $small = $this->request($schedule, workload: $this->workload($policy, 2, 2));
        $large = $this->request($schedule, workload: $this->workload($policy, 3, 3));

        self::assertSame([
            'assignments' => [
                1 => $this->destination(self::TUESDAY),
                2 => $this->destination(self::WEDNESDAY),
                3 => $this->destination(self::TUESDAY),
                4 => $this->destination(self::WEDNESDAY),
            ],
            'issues' => [],
        ], $this->allocate([1 => $small, 2 => $small, 3 => $large, 4 => $large]));
    }

    public function testExhaustedSearchReportsItsBoundAndRetainsSafePartialAssignments(): void
    {
        $schedule = $this->schedule([
            'slots' => "06:00-07:00\n08:00-09:00\n10:00-11:00\n12:00-13:00\n14:00-15:00\n16:00-17:00",
        ]);
        $requests = array_fill(1, 10, $this->request(
            $schedule, workload: $this->workload(new Policy('day||5', ''), 0, 1)
        ));

        $result = $this->allocate($requests, through: self::TUESDAY);

        self::assertCount(5, $result['assignments']);
        self::assertSame(array_fill(6, 5, 'search_limit'), $result['issues']);
    }

    private function allocate(
        array $requests,
        array $counts = [],
        string $through = self::WEDNESDAY,
        bool $preferSame = false
    ): array {
        return (new Allocator(new Calendar()))->allocate(
            $requests, $counts, new DateTimeImmutable('2026-12-21T08:00:00+00:00'),
            self::TUESDAY, $through, $preferSame
        );
    }

    private function schedule(array $settings): Schedule
    {
        return Schedule::fromArray($settings + [
            'weekdays' => '1,2,3,4,5,6,7',
            'blackouts' => '',
            'slots' => '',
            'lead_days' => 0,
            'horizon' => 14,
            'cutoff' => '',
            'day_limit' => 0,
        ]);
    }

    private function request(Schedule $schedule, string $slot = '', ?Workload $workload = null): array
    {
        return ['schedule' => $schedule, 'workload' => $workload, 'slot' => $slot];
    }

    private function destination(string $date, string $slot = ''): array
    {
        return ['date' => $date, 'slot' => $slot];
    }

    private function workload(Policy $policy, int $mass, int $minutes): Workload
    {
        return new Workload($policy, 'kgs', new Demand($mass * Demand::MASS_SCALE, $minutes));
    }
}

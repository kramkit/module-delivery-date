<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Dispatch;
use KramKit\DeliveryDate\Model\Fleet;
use KramKit\DeliveryDate\Model\Utilization;
use KramKit\DeliveryDate\Model\Workload;
use KramKit\DeliveryDate\Model\Load\Policy;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class DispatchTest extends TestCase
{
    public function testBusyDayLimitsSqlRowsAndKeepsFullDayLoadHoldsConflictsAndReminderCounts(): void
    {
        $timezone = new DateTimeZone('UTC');
        $date = (new DateTimeImmutable('today', $timezone))->format('Y-m-d');
        $orders = [];
        for ($id = 1; $id <= 123; $id++) {
            $orders[] = [
                'entity_id' => $id, 'kramkit_delivery_slot' => '09:00-12:00',
                'reminder_id' => $id <= 23 ? $id : null,
                'reminder_notice' => 'sent', 'reminder_reply' => $id <= 23 ? 'help' : null,
                Workload::MASS => 1000000000000, Workload::MINUTES => 10,
            ];
        }
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::once())->method('counts')->willReturn([
            $date => [
                'total' => 123, 'slots' => ['09:00-12:00' => 123],
                'load' => ['mass' => 123000000000000, 'minutes' => 1230, 'missing' => 3],
                'window_load' => ['09:00-12:00' => [
                    'mass' => 123000000000000, 'minutes' => 1230, 'missing' => 3,
                ]],
            ],
        ]);
        $capacity->expects(self::once())->method('withHolds')->willReturnCallback(
            static function (array $counts) use ($date): array {
                self::assertSame(123, $counts[$date]['total']);
                $counts[$date]['total'] += 2;
                $counts[$date]['slots']['09:00-12:00'] += 2;
                $counts[$date]['load']['mass'] += 2000000000000;
                $counts[$date]['window_load']['09:00-12:00']['mass'] += 2000000000000;
                return $counts;
            }
        );
        $sales = $this->connection();
        $sales->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $query) use ($orders): array {
                self::assertSame(50, $query->getPart(Select::LIMIT_COUNT));
                self::assertSame(50, $query->getPart(Select::LIMIT_OFFSET));
                self::assertSame([
                    ['booked.kramkit_delivery_slot', 'ASC'], ['booked.entity_id', 'ASC'],
                ], $query->getPart(Select::ORDER));
                return array_slice($orders, 50, 50);
            }
        );
        $sales->expects(self::exactly(2))->method('fetchPairs')->willReturnCallback(
            static function (Select $query) use ($date): array {
                if ($query->getPart(Select::GROUP) === ['reminder_status']) {
                    self::assertNull($query->getPart(Select::LIMIT_COUNT));
                    self::assertSame([], $query->getPart(Select::ORDER));
                    self::assertSame(Select::LEFT_JOIN, $query->getPart(Select::FROM)['reminder']['joinType']);
                    $columns = $query->getPart(Select::COLUMNS);
                    self::assertCount(2, $columns);
                    self::assertStringContainsString("reminder.reminder_id IS NULL THEN 'none'", (string)$columns[0][1]);
                    self::assertStringContainsString("THEN 'unanswered'", (string)$columns[0][1]);
                    self::assertSame('COUNT(*)', (string)$columns[1][1]);
                    return ['none' => '100', 'help' => '23'];
                }
                return [$date => '23'];
            }
        );
        $load = new Workload(new Policy("day|200|2000\n09:00-12:00|200|2000", '', 'kg'), 'kg');
        $day = $this->dispatch($capacity, $timezone, $sales, 10, $load)->day(7, $date, true, 2);

        self::assertCount(50, $day['orders']);
        self::assertSame(range(51, 100), array_column($day['orders'], 'entity_id'));
        self::assertSame(['page' => 2, 'pages' => 3, 'pageSize' => 50, 'total' => 123, 'from' => 51, 'through' => 100], $day['pagination']);
        self::assertSame(123, $day['used']);
        self::assertSame(123, $day['week'][$date]['used']);
        self::assertSame(2, $day['holds']);
        self::assertSame(3, $day['missing']);
        self::assertSame('123', $day['metrics']['mass']['used']);
        self::assertSame('125', $day['occupied_metrics']['mass']['used']);
        self::assertSame(['none' => 100, 'help' => 23], $day['reminderCounts']);
        self::assertSame([$date => 23], $day['upcomingHelp']);
        self::assertNotEmpty($day['upcomingConflicts'][$date]);
        self::assertSame('none', $day['orders'][0]['reminder_status']);
    }

    public function testPageNumbersClampToTheExistingDayIncludingAnEmptyDay(): void
    {
        $timezone = new DateTimeZone('UTC');
        $date = (new DateTimeImmutable('today', $timezone))->format('Y-m-d');
        foreach ([[123, -5, 1, 0], [123, 99, 3, 100], [0, 99, 1, 0]] as [$total, $requested, $page, $offset]) {
            $capacity = $this->createMock(Capacity::class);
            $capacity->expects(self::once())->method('counts')->willReturn([
                $date => ['total' => $total, 'slots' => ['' => $total]],
            ]);
            $sales = $this->connection();
            $sales->expects($total ? self::once() : self::never())->method('fetchAll')->willReturnCallback(
                static function (Select $query) use ($offset): array {
                    self::assertSame(50, $query->getPart(Select::LIMIT_COUNT));
                    self::assertSame($offset, $query->getPart(Select::LIMIT_OFFSET));
                    return [];
                }
            );
            $sales->expects(self::exactly($total ? 2 : 1))->method('fetchPairs')->willReturn([]);
            $actual = $this->dispatch($capacity, $timezone, $sales)->day(7, $date, true, $requested);
            self::assertSame($page, $actual['pagination']['page']);
            self::assertSame($total, $actual['pagination']['total']);
            self::assertSame($total ? $offset + 1 : 0, $actual['pagination']['from']);
            self::assertSame(min($offset + 50, $total), $actual['pagination']['through']);
            self::assertSame($total, $actual['used']);
        }
    }

    public function testTodayUsesOneAggregateAndKeepsSelectedOrdersConsistentWithReview(): void
    {
        $timezone = new DateTimeZone('Pacific/Kiritimati');
        $today = new DateTimeImmutable('today', $timezone);
        $date = $today->format('Y-m-d');
        $last = $today->modify('+89 days')->format('Y-m-d');
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::never())->method('withHolds');
        $capacity->expects(self::once())->method('counts')->with(
            7, $today->modify('monday this week')->format('Y-m-d'), $last, null, false
        )->willReturn([
            $last => ['total' => 3, 'slots' => ['' => 3]],
            $date => ['total' => 5, 'slots' => ['' => 5]],
            $today->modify('-1 day')->format('Y-m-d') => ['total' => 3, 'slots' => ['' => 3]],
            $today->modify('+90 days')->format('Y-m-d') => ['total' => 3, 'slots' => ['' => 3]],
        ]);
        $sales = $this->connection();
        $sales->expects(self::once())->method('fetchAll')->willReturn([['kramkit_delivery_slot' => '', 'reminder_id' => null]]);
        $sales->expects(self::once())->method('fetchPairs')->willReturn([]);
        $day = $this->dispatch($capacity, $timezone, $sales)->day(7, '');

        self::assertSame($date, $day['date']);
        self::assertSame($date, $day['reviewFrom']);
        self::assertSame($last, $day['reviewThrough']);
        self::assertSame(1, $day['week'][$date]['used']);
        self::assertSame([
            $last => [['type' => 'stops', 'slot' => null, 'used' => 3, 'limit' => 1]],
        ], $day['upcomingConflicts']);
    }

    public function testFarSelectedDateKeepsSeparateBoundedRangesAndExportSkipsBoth(): void
    {
        $timezone = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $timezone);
        $date = '2020-12-31';
        $capacity = $this->createMock(Capacity::class);
        $ranges = [];
        $capacity->expects(self::exactly(2))->method('counts')->willReturnCallback(
            function ($store, $from, $through, $exclude, $includeLoad) use (&$ranges): array {
                self::assertSame(7, $store);
                self::assertNull($exclude);
                self::assertFalse($includeLoad);
                $ranges[] = [$from, $through];
                return [];
            }
        );
        $sales = $this->connection();
        $sales->expects(self::once())->method('fetchPairs')->willReturn([]);
        $parts = [];
        $sales->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(
            static function (Select $query) use (&$parts): array {
                self::assertNull($query->getPart(Select::LIMIT_COUNT));
                $parts[] = array_keys($query->getPart(Select::FROM));
                return [];
            }
        );
        $dispatch = $this->dispatch($capacity, $timezone, $sales);
        self::assertSame([], $dispatch->day(7, $date)['upcomingConflicts']);
        self::assertSame(['date' => $date, 'orders' => []], $dispatch->day(7, $date, false));
        self::assertSame([['booked', 'reminder'], ['booked']], $parts);
        self::assertSame([
            [$today->format('Y-m-d'), $today->modify('+89 days')->format('Y-m-d')],
            ['2020-12-28', '2021-01-03'],
        ], $ranges);
    }

    public function testCurrentReminderStatusesAndFleetHelpUseTwoBoundedReads(): void
    {
        $timezone = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $timezone);
        $date = $today->format('Y-m-d');
        $through = $today->modify('+89 days')->format('Y-m-d');
        $capacity = $this->createStub(Capacity::class);
        $sales = $this->connection();
        $current = 'reminder.order_id = booked.entity_id'
            . ' AND reminder.revision = booked.kramkit_delivery_revision'
            . ' AND reminder.store_id = booked.store_id'
            . ' AND reminder.delivery_date = booked.kramkit_delivery_date'
            . " AND COALESCE(reminder.delivery_slot, '') = COALESCE(booked.kramkit_delivery_slot, '')"
            . ' AND reminder.timezone = booked.kramkit_delivery_timezone';
        $statuses = [
            'confirmed' => ['sent', 'confirmed'], 'help' => ['sent', 'help'], 'resolved' => ['sent', 'resolved'],
            'unanswered' => ['sent', null], 'failed' => ['failed', null], 'uncertain' => ['uncertain', null],
            'skipped' => ['skipped', null], 'sending' => ['sending', null], 'pending' => ['pending', null],
        ];
        $sales->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $query) use ($date, $current, $statuses): array {
                $join = $query->getPart(Select::FROM)['reminder'];
                self::assertSame(Select::LEFT_JOIN, $join['joinType']);
                self::assertSame($current, $join['joinCondition']);
                self::assertSame([
                    ['reminder', 'reminder_id', null], ['reminder', 'notice', 'reminder_notice'],
                    ['reminder', 'reply', 'reminder_reply'],
                ], array_values(array_filter($query->getPart(Select::COLUMNS), static fn ($col) => $col[0] === 'reminder')));
                self::assertSame([
                    '(booked.store_id IN (7,8))', "AND (booked.kramkit_delivery_date = '$date')",
                    "AND (booked.state IS NULL OR booked.state <> 'canceled')",
                ], $query->getPart(Select::WHERE));
                $orders = [['kramkit_delivery_slot' => '', 'reminder_id' => null]];
                foreach ($statuses as [$notice, $reply]) {
                    $orders[] = [
                        'kramkit_delivery_slot' => '', 'reminder_id' => (string)count($orders),
                        'reminder_notice' => $notice, 'reminder_reply' => $reply,
                    ];
                }
                return $orders;
            }
        );
        $sales->expects(self::once())->method('fetchPairs')->willReturnCallback(
            static function (Select $query) use ($date, $through, $current): array {
                $join = $query->getPart(Select::FROM)['booked'];
                self::assertSame(Select::INNER_JOIN, $join['joinType']);
                self::assertSame($current, $join['joinCondition']);
                self::assertSame(['reminder.delivery_date'], $query->getPart(Select::GROUP));
                self::assertCount(2, $query->getPart(Select::COLUMNS));
                self::assertSame([
                    "(reminder.reply = 'help')", 'AND (reminder.store_id IN (7,8))',
                    "AND (reminder.delivery_date >= '$date')", "AND (reminder.delivery_date <= '$through')",
                    "AND (booked.state IS NULL OR booked.state <> 'canceled')",
                ], $query->getPart(Select::WHERE));
                return [$date => '1', $through => '3'];
            }
        );

        $day = $this->dispatch($capacity, $timezone, $sales)->day(7, $date);
        $expected = ['none', ...array_keys($statuses)];
        self::assertSame($expected, array_column($day['orders'], 'reminder_status'));
        self::assertSame(array_fill_keys($expected, 1), $day['reminderCounts']);
        self::assertSame([$date => 1, $through => 3], $day['upcomingHelp']);
    }

    public function testTemporaryHoldsOccupyMeasuredCapacityWithoutChangingOrdersOrConflicts(): void
    {
        $timezone = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $timezone);
        $date = $today->format('Y-m-d');
        $end = $today->modify('+89 days')->format('Y-m-d');
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::once())->method('counts')->willReturn([]);
        $capacity->expects(self::once())->method('withHolds')->willReturnCallback(
            static function (array $counts, int $store, string $from, string $through, bool $includeLoad)
            use ($today, $date, $end): array {
                self::assertSame(7, $store);
                self::assertSame($today->modify('monday this week')->format('Y-m-d'), $from);
                self::assertSame($end, $through);
                self::assertTrue($includeLoad);
                self::assertSame(1, $counts[$date]['total']);
                $counts[$date] = [
                    'total' => 2, 'slots' => ['09:00-12:00' => 2],
                    'load' => ['mass' => 3000000000000, 'minutes' => 40],
                    'window_load' => ['09:00-12:00' => ['mass' => 3000000000000, 'minutes' => 40]],
                ];
                return $counts;
            }
        );
        $sales = $this->connection();
        $sales->expects(self::once())->method('fetchAll')->willReturn([[
            'entity_id' => 123, 'kramkit_delivery_slot' => '09:00-12:00', 'reminder_id' => null,
            Workload::MASS => 1000000000000, Workload::MINUTES => 10,
        ]]);
        $sales->method('fetchPairs')->willReturn([]);
        $schedule = Schedule::fromArray([
            'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 0, 'horizon' => 2, 'cutoff' => '',
            'day_limit' => 1, 'blackouts' => '', 'slots' => '09:00-12:00|1',
        ]);
        $load = new Workload(new Policy("day|2|30\n09:00-12:00|2|30", '', 'kg'), 'kg');
        $actual = $this->dispatch($capacity, $timezone, $sales, 10, $load, $schedule)->day(7, $date);
        self::assertSame([123], array_column($actual['orders'], 'entity_id'));
        self::assertSame(1, $actual['used']);
        self::assertSame(1, $actual['holds']);
        self::assertSame(1, $actual['week'][$date]['holds']);
        self::assertSame(1, $actual['windows']['09:00-12:00']['used']);
        self::assertSame(1, $actual['windows']['09:00-12:00']['holds']);
        self::assertSame('1', $actual['metrics']['mass']['used']);
        self::assertSame('3', $actual['occupied_metrics']['mass']['used']);
        self::assertSame('0', $actual['occupied_metrics']['mass']['remaining']);
        self::assertSame('0', $actual['windows']['09:00-12:00']['occupied_metrics']['minutes']['remaining']);
        self::assertFalse($actual['review']);
        self::assertSame([], $actual['upcomingConflicts']);
    }

    public function testFarDateHoldsUseTheSameBoundedRangesAndExportsSkipHolds(): void
    {
        $timezone = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $timezone);
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::exactly(2))->method('counts')->willReturn([]);
        $ranges = [];
        $capacity->expects(self::exactly(2))->method('withHolds')->willReturnCallback(
            static function (array $counts, int $store, string $from, string $through, bool $includeLoad)
            use (&$ranges): array {
                self::assertSame(7, $store);
                self::assertFalse($includeLoad);
                $ranges[] = [$from, $through];
                if ($from === '2020-12-28') {
                    $counts['2020-12-31'] = ['total' => 1, 'slots' => ['14:00-17:00' => 1]];
                }
                return $counts;
            }
        );
        $sales = $this->connection();
        $sales->expects(self::exactly(2))->method('fetchAll')->willReturn([]);
        $sales->method('fetchPairs')->willReturn([]);
        $dispatch = $this->dispatch($capacity, $timezone, $sales, 10);
        $day = $dispatch->day(7, '2020-12-31');
        self::assertSame([], $day['orders']);
        self::assertSame(0, $day['used']);
        self::assertSame(1, $day['holds']);
        self::assertSame(0, $day['windows']['14:00-17:00']['used']);
        self::assertSame(1, $day['windows']['14:00-17:00']['holds']);
        self::assertFalse($day['review']);
        self::assertSame([], $day['upcomingConflicts']);
        self::assertSame(['date' => '2020-12-31', 'orders' => []], $dispatch->day(7, '2020-12-31', false));
        self::assertSame([
            [$today->format('Y-m-d'), $today->modify('+89 days')->format('Y-m-d')],
            ['2020-12-28', '2021-01-03'],
        ], $ranges);
    }

    private function connection(): Mysql&MockObject
    {
        $sales = $this->createMock(Mysql::class);
        $sales->method('select')->willReturnCallback(static fn (): Select => new Select($sales, new SelectRenderer([])));
        $sales->method('quoteInto')->willReturnCallback(
            static fn (string $condition, string|array $value): string => str_replace(
                '?', is_array($value) ? implode(',', $value) : "'$value'", $condition
            )
        );
        return $sales;
    }

    private function dispatch(
        Capacity $capacity,
        DateTimeZone $timezone,
        Mysql $sales,
        int $holdMinutes = 0,
        ?Workload $load = null,
        ?Schedule $schedule = null
    ): Dispatch {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(7);
        $store->method('getName')->willReturn('English');
        $store->method('getCode')->willReturn('en');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([$store]);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($sales);
        $resource->method('getTableName')->willReturnArgument(0);
        $fleet = $this->createStub(Fleet::class);
        $fleet->method('members')->willReturn([7, 8]);
        $fleet->method('owner')->willReturn(7);
        $config = $this->createStub(Config::class);
        $config->method('holdMinutes')->willReturn($holdMinutes);
        $config->method('workload')->willReturn($load);
        $config->method('timezone')->willReturn($timezone);
        $config->method('schedule')->willReturn($schedule ?? Schedule::fromArray([
            'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 0, 'horizon' => 2, 'cutoff' => '',
            'day_limit' => 1, 'blackouts' => '', 'slots' => '',
        ]));

        return new Dispatch($stores, $resource, $config, $fleet, $capacity, new Utilization());
    }
}

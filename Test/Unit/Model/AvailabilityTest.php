<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Availability;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Workload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AvailabilityTest extends TestCase
{
    private function date(int $offset): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify("+$offset days")->format('Y-m-d');
    }

    private function schedule(array $fields = []): Schedule
    {
        return Schedule::fromArray($fields + [
            'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 1, 'horizon' => 90,
            'slots' => '', 'day_limit' => 1, 'cutoff' => '', 'blackouts' => '',
        ]);
    }

    private function service(Capacity $capacity, int $minutes = 0): Availability
    {
        $config = $this->createStub(Config::class);
        $config->method('timezone')->willReturn(new DateTimeZone('UTC'));
        $config->method('holdMinutes')->willReturn($minutes);
        return new Availability($config, new Calendar(), $capacity);
    }

    public function testFullCalendarStillUsesOneRangePerSource(): void
    {
        $capacity = $this->createMock(Capacity::class);
        $from = $this->date(0);
        $through = $this->date(89);
        $capacity->expects(self::once())->method('counts')->with(2, $from, $through, 21, false)->willReturn([]);
        $capacity->expects(self::once())->method('withHolds')->with([], 2, $from, $through, false, 8)->willReturn([]);
        self::assertCount(90, $this->service($capacity, 5)->days(2, $this->schedule(), null, 21, null, 8));
    }

    public function testTargetUsesOneDateAndPreservesOrderAndQuoteExclusions(): void
    {
        $capacity = $this->createMock(Capacity::class);
        $date = $this->date(85);
        $capacity->expects(self::once())->method('counts')->with(2, $date, $date, 7, false)->willReturn([]);
        $capacity->expects(self::once())->method('withHolds')->with([], 2, $date, $date, false, 83)->willReturn([]);
        $service = $this->service($capacity, 10);
        self::assertSame([$date], array_column($service->days(2, $this->schedule(), $date, 7, null, 83), 'date'));
        self::assertSame([], $service->days(2, $this->schedule(), $this->date(90)));
    }

    public function testUnlimitedCalendarAndImpossibleLeadNeverReadCapacity(): void
    {
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::never())->method('counts');
        $capacity->expects(self::never())->method('withHolds');
        $service = $this->service($capacity, 15);
        self::assertSame($this->date(1), $service->firstDate(2, $this->schedule(['day_limit' => 0])));
        self::assertNull($service->firstDate(2, $this->schedule(['lead_days' => 8, 'horizon' => 8])));
    }

    public function testCartEstimateUsesItsOwnHoldAndSkipsFullOrOverweightDates(): void
    {
        $capacity = $this->createMock(Capacity::class);
        $base = [$this->date(1) => ['total' => 1], $this->date(2) => ['load' => ['mass' => 1]]];
        $capacity->expects(self::once())->method('counts')->with(2, $this->date(1), $this->date(7), null, true)
            ->willReturn($base);
        $capacity->expects(self::once())->method('withHolds')
            ->with($base, 2, $this->date(1), $this->date(7), true, 17)
            ->willReturn($base + [$this->date(3) => ['total' => 1]]);
        $load = new Workload(new Policy('day|1|', ''), 'kgs', new Demand(1_000_000_000_000, 0));
        self::assertSame($this->date(4), $this->service($capacity, 5)->firstDate(2, $this->schedule(), $load, 17));
    }

    #[DataProvider('boundaries')]
    public function testBoundedEstimateMatchesTheCompleteCalendar(int $horizon, int $firstFree, int $calls): void
    {
        $counts = [];
        for ($i = 0; $i < $firstFree; $i++) {
            $counts[$this->date($i)] = ['total' => 1];
        }
        $capacity = $this->createMock(Capacity::class);
        $ranges = [];
        $capacity->expects(self::exactly($calls))->method('counts')->willReturnCallback(
            static function (int $store, string $from, string $through) use ($counts, &$ranges): array {
                $ranges[] = [$from, $through];
                return array_filter($counts, static fn (string $date): bool => $date >= $from && $date <= $through, ARRAY_FILTER_USE_KEY);
            }
        );
        $capacity->expects(self::never())->method('withHolds');
        $schedule = $this->schedule(['horizon' => $horizon]);
        $calendar = (new Calendar())->days($schedule, new DateTimeImmutable('now', new DateTimeZone('UTC')), $counts);
        $open = array_values(array_filter($calendar, static fn (array $day): bool => $day['slots'] !== []));
        self::assertSame($open[0]['date'] ?? null, $this->service($capacity)->firstDate(2, $schedule));
        self::assertSame([$this->date(1), $this->date(min($horizon - 1, 7))], $ranges[0]);
        if ($calls === 2) {
            self::assertSame([$this->date(8), $this->date($horizon - 1)], $ranges[1]);
        }
    }

    public static function boundaries(): iterable
    {
        yield 'short calendar' => [4, 9, 1];
        yield 'first week' => [90, 7, 1];
        yield 'first day of second range' => [90, 8, 2];
        yield 'last allowed day' => [90, 89, 2];
        yield 'full horizon' => [90, 90, 2];
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Calendar;

use DateTimeImmutable;
use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Rules;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Calendar\ServiceRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServiceRulesTest extends TestCase
{
    public function testMostSpecificGroupAndItemRulesWinIndependentlyOfRowOrder(): void
    {
        $rules = new ServiceRules("*|8\r\n0|2\r\n7|3", "*|7\nFRESH-*|6\nFRESH-BOWL-*|5\nFRESH-BOWL-É|4\n0|1");
        $base = $this->schedule();

        self::assertSame(2, $rules->apply($base, 0, [])->leadDays);
        self::assertSame(3, $rules->apply($base, 7, [])->leadDays);
        self::assertSame(8, $rules->apply($base, 9, [])->leadDays);
        self::assertSame(4, $rules->apply($base, 0, ['FRESH-BOWL-É'])->leadDays);
        self::assertSame(5, $rules->apply($base, 0, ['FRESH-BOWL-A'])->leadDays);
        self::assertSame(6, $rules->apply($base, 0, ['FRESH-BOX'])->leadDays);
        self::assertSame(7, $rules->apply($base, 0, ['fresh-bowl-é'])->leadDays);
        self::assertSame(2, $rules->apply($base, 0, ['0'])->leadDays);
        self::assertSame(7, $rules->apply($base, 0, ['00'])->leadDays);
    }

    public function testRestrictionsIntersectWithRouteAndPreparationAndPreserveSpecialDates(): void
    {
        $routeRules = new Rules('*|*|*|2|1,2,3,5|09:00,14:00|12:30', 'FRESH-*|4');
        $base = $routeRules->apply($this->schedule(), 'local_ground', 'CA', 'A1B', ['FRESH-FOOD', 'BOX-A']);
        $rules = new ServiceRules(
            '2|2|2,3,5|09:00,14:00|13:00',
            "FRESH-*|3|3,4,5|*|12:00\nBOX-A|1|2,5|14:00"
        );

        $schedule = $rules->apply($base, 2, ['FRESH-FOOD', 'BOX-A']);

        self::assertSame(4, $schedule->leadDays);
        self::assertSame(720, $schedule->cutoff);
        self::assertSame([5], $schedule->deliveryDays);
        self::assertSame(['14:00'], $schedule->windowStarts);
        self::assertSame([1, 2, 3, 5], $base->deliveryDays);

        $days = array_column(
            (new Calendar())->days($schedule, new DateTimeImmutable('2027-01-04 08:00 UTC')),
            null,
            'date'
        );
        self::assertSame('blackout', $days['2027-01-06']['reason']);
        self::assertSame([['id' => '14:00-18:00', 'limit' => 3]], $days['2027-01-15']['slots']);
    }

    public function testIncompatibleRestrictionsStayUnavailableWhenMoreRulesApply(): void
    {
        $base = $this->schedule()->restrict(0, [1], ['09:00']);
        $dayConflict = (new ServiceRules('0|0|2', 'A|0|1'))
            ->apply($base, 0, ['A']);
        $windowConflict = (new ServiceRules('0|0|*|14:00', 'A|0|*|09:00'))
            ->apply($base, 0, ['A']);

        self::assertSame([0], $dayConflict->deliveryDays);
        self::assertSame(['!'], $windowConflict->windowStarts);
        foreach ([$dayConflict, $windowConflict] as $restricted) {
            $days = (new Calendar())->days($restricted, new DateTimeImmutable('2027-01-04 08:00 UTC'));
            foreach ($days as $day) {
                self::assertSame([], $day['slots']);
            }
        }
    }

    public function testUnconfiguredOrUnmatchedRulesLeaveTheScheduleAsIs(): void
    {
        $base = $this->schedule();
        self::assertSame($base, (new ServiceRules('', ''))->apply($base, 0, ['A']));
        self::assertSame($base, (new ServiceRules('1|6', 'ABC*|8'))->apply($base, 0, ['ABD']));
    }

    public function testWhitespaceAndInternationalSkuSelectorsAreSupported(): void
    {
        $sku = str_repeat('é', 64);
        $rules = new ServiceRules(" \t\n 4294967295 | 0 | 1 , 5 | 09:00 , 14:00 | 00:00 ", "$sku|90");

        $schedule = $rules->apply($this->schedule(), 4294967295, [$sku]);

        self::assertSame(90, $schedule->leadDays);
        self::assertSame([1, 5], $schedule->deliveryDays);
        self::assertSame(['09:00', '14:00'], $schedule->windowStarts);
        self::assertSame(0, $schedule->cutoff);
    }

    #[DataProvider('invalidRules')]
    public function testRejectsInvalidRules(string $groups, string $items, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new ServiceRules($groups, $items);
    }

    public static function invalidRules(): iterable
    {
        yield 'missing lead' => ['0', '', 'Customer group schedules line 1'];
        yield 'leading-zero group' => ['01|2', '', 'Customer group schedules line 1'];
        yield 'negative group' => ['-1|2', '', 'Customer group schedules line 1'];
        yield 'group overflow' => ['4294967296|2', '', 'Customer group schedules line 1'];
        yield 'duplicate group' => ["7|2\n\n 7|3", '', 'Customer group schedules line 3'];
        yield 'duplicate fallback' => ['', "*|2\r\n*|3", 'Item schedules line 2'];
        yield 'duplicate prefix' => ['', "A*|2\rA*|3", 'Item schedules line 2'];
        yield 'duplicate exact SKU' => ['', "A|2\nA|3", 'Item schedules line 2'];
        yield 'malformed wildcard' => ['', 'A**|3', 'Item schedules line 1'];
        yield 'internal wildcard' => ['', 'A*B|3', 'Item schedules line 1'];
        yield 'control character' => ['', "A\x00|1", 'Item schedules line 1'];
        yield 'invalid UTF-8' => ['', "A\xff|1", 'Item schedules requires valid UTF-8'];
        yield 'overlong SKU' => ['', str_repeat('é', 65) . '|1', 'Item schedules line 1'];
        yield 'lead limit' => ['0|91', '', 'Customer group schedules line 1'];
        yield 'extra field' => ['0|1|*|*|*|*', '', 'Customer group schedules line 1'];
        yield 'empty optional field' => ['0|1||09:00', '', 'Customer group schedules line 1'];
        yield 'Sunday numbering' => ['0|1|0', '', 'Customer group schedules line 1'];
        yield 'duplicate weekdays' => ['0|1|1,1', '', 'Customer group schedules line 1'];
        yield 'duplicate starts' => ['', 'A|1|*|09:00,09:00', 'Item schedules line 1'];
        yield 'invalid start' => ['', 'A|1|*|09:60', 'Item schedules line 1'];
        yield 'invalid cutoff' => ['', 'A|1|*|*|24:00', 'Item schedules line 1'];
        yield 'too many rules' => [
            implode("\n", array_map(static fn (int $id): string => $id . '|1', range(0, 500))),
            '',
            'Customer group schedules line 501',
        ];
        yield 'too many bytes' => ['', str_repeat("\n", 65536), 'Item schedules requires valid UTF-8'];
    }

    private function schedule(): Schedule
    {
        return Schedule::fromArray([
            'weekdays' => '1,2,3,4,5',
            'lead_days' => 0,
            'horizon' => 14,
            'cutoff' => '15:00',
            'slots' => "09:00-12:00|2\n14:00-17:00|1",
            'day_limit' => 2,
            'blackouts' => '2027-01-06',
            'special_dates' => '2027-01-15|4|14:00-18:00@3',
        ]);
    }
}

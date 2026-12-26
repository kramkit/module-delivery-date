<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Calendar;

use DateTimeImmutable;
use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Rules;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    private function schedule(): Schedule
    {
        return Schedule::fromArray([
            'weekdays' => '1,2,3,4,5', 'lead_days' => 1, 'horizon' => 14, 'cutoff' => '15:00',
            'slots' => "09:00-12:00|2\n14:00-17:00|1", 'day_limit' => 2, 'blackouts' => '2027-01-06',
        ]);
    }

    public function testFirstZoneAndSlowestPhysicalItemRestrictBaseSchedule(): void
    {
        $rules = new Rules(
            "local_ground|ca|a1-b|2|5|14:00|12:00\n*|*|*|8",
            "BOX-*|3\nBOX-A|2\nDESK|4"
        );
        $base = $this->schedule();
        $result = $rules->apply($base, 'local_ground', 'CA', 'A1B 2C3', ['BOX-A', 'DESK']);
        self::assertSame(4, $result->leadDays);
        self::assertSame(720, $result->cutoff);
        self::assertSame(1, $base->leadDays);
        self::assertSame($base->slots, $result->slots);
        $days = (new Calendar())->days($result, new DateTimeImmutable('2027-01-04 10:00 UTC'));
        self::assertSame('blackout', $days[2]['reason']);
        self::assertSame('lead', $days[4]['reason']);
        self::assertSame('route', $days[7]['reason']);
        self::assertSame([['id' => '14:00-17:00', 'limit' => 1]], $days[11]['slots']);
        self::assertSame(8, $rules->apply($base, 'local_express', 'CA', 'A1B', [])->leadDays);
        self::assertSame(8, $rules->apply($base, 'local_ground', 'CA', '', [])->leadDays);
    }

    public function testRouteCannotLoosenCalendarAndExactItemsDoNotMatchVariants(): void
    {
        $rules = new Rules('*|*|*|0|*|*|16:00', "DESK|4\nBOX-*|3");
        $schedule = $rules->apply($this->schedule(), '', '', '', ['DESK-A']);
        self::assertSame(1, $schedule->leadDays);
        self::assertSame(900, $schedule->cutoff);
        self::assertSame(3, $rules->apply($schedule, '', '', '', ['BOX-A'])->leadDays);
    }

    #[DataProvider('badRules')]
    public function testRejectsAmbiguousOrMalformedConfiguration(string $routes, string $products): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Rules($routes, $products);
    }

    public static function badRules(): iterable
    {
        yield ['pickup|US|123|2', ''];
        yield ['*|usa|123|3', ''];
        yield ['*|US|12*|2', ''];
        yield ['*|*|*|2|0', ''];
        yield ['*|*|*|2|*|24:01', ''];
        yield ['*|*|*|2|*|*|09:60', ''];
        yield ['', 'DESK|91'];
        yield ['', 'DES*K|1'];
        yield ['', str_repeat("A|2\n", 501)];
    }
}

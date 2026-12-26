<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Load;

use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PolicyTest extends TestCase
{
    public function testSelectsDailyAndWindowLimitsIndependently(): void
    {
        $policy = new Policy(
            "day|250.5|480\r\n"
            . "day|175||1, 3\n"
            . "*|90|150\n"
            . "*|65|100|1\n"
            . "09:00-12:00|50|65\n"
            . "09:00-12:00|30|40|1\n"
            . "13:00-14:00||0|2\n",
            ''
        );

        self::assertTrue($policy->hasLimits());
        self::assertSame(['mass' => 175 * Demand::MASS_SCALE, 'minutes' => null], $policy->dayLimits('2026-12-28'));
        self::assertSame(['mass' => 250_500_000_000_000, 'minutes' => 480], $policy->dayLimits('2026-12-29'));
        self::assertSame(
            ['mass' => 30 * Demand::MASS_SCALE, 'minutes' => 40],
            $policy->windowLimits('2026-12-28', '09:00-12:00')
        );
        self::assertSame(
            ['mass' => 50 * Demand::MASS_SCALE, 'minutes' => 65],
            $policy->windowLimits('2026-12-29', '09:00-12:00')
        );
        self::assertSame(
            ['mass' => 65 * Demand::MASS_SCALE, 'minutes' => 100],
            $policy->windowLimits('2026-12-28', '13:00-14:00')
        );
        self::assertSame(['mass' => null, 'minutes' => null], $policy->windowLimits('2026-12-29', '13:00-14:00'));
        self::assertSame(['mass' => null, 'minutes' => null], $policy->windowLimits('2026-12-29', ''));
        self::assertFalse((new Policy("day||\n*|0|0", ''))->hasLimits());
    }

    public function testFitsWithExactBoundariesAndIntegerExtremes(): void
    {
        $limits = ['mass' => PHP_INT_MAX, 'minutes' => 20];
        $used = new Demand(PHP_INT_MAX - 10, 11);
        self::assertTrue(Policy::fits($limits, new Demand(10, 9), $used));
        self::assertFalse(Policy::fits($limits, new Demand(11, 9), $used));
        self::assertFalse(Policy::fits($limits, new Demand(10, 10), $used));
        self::assertFalse(Policy::fits(['mass' => null, 'minutes' => 10], new Demand(), $used));
        self::assertTrue(Policy::fits(['mass' => null, 'minutes' => null], new Demand(PHP_INT_MAX, 10), $used));
    }

    public function testMatchesExactSkusAndLongestPrefixesWithCaseSensitivity(): void
    {
        $policy = new Policy('', "*|10\nSOFA-*|15\nSOFA-XL*|21\nSOFA-XL|0\nÄSOP-*|9\n42*|4");

        self::assertSame(10, $policy->baseMinutes());
        self::assertSame(15, $policy->perUnitMinutes('SOFA-S'));
        self::assertSame(21, $policy->perUnitMinutes('SOFA-XL-RED'));
        self::assertSame(0, $policy->perUnitMinutes('SOFA-XL'));
        self::assertSame(0, $policy->perUnitMinutes('sofa-s'));
        self::assertSame(9, $policy->perUnitMinutes('ÄSOP-01'));
        self::assertSame(4, $policy->perUnitMinutes('4242'));
    }

    public function testUsesExactPoundConversionForRepeatedOrders(): void
    {
        $policy = new Policy('day|7|', '', 'lbs');
        $limit = $policy->dayLimits('2026-12-28');
        $order = Demand::forProduct('BOX', 1, $policy, 'lbs');

        self::assertSame(453_592_370_000, $order->mass);
        self::assertSame(7 * $order->mass, $limit['mass']);
        self::assertTrue(Policy::fits($limit, $order, new Demand(6 * $order->mass)));
        self::assertFalse(Policy::fits($limit, $order, new Demand(7 * $order->mass)));
        self::assertSame('7', $policy->formatMass($limit['mass']));
        self::assertSame('2.2046', $policy->formatMass(Demand::MASS_SCALE));
        self::assertSame('0.4536', (new Policy('', ''))->formatMass($order->mass));
        self::assertSame('lbs', $policy->weightUnit());
    }

    #[DataProvider('invalidRules')]
    public function testRejectsInvalidRules(string $limits, string $times, string $unit = 'kgs'): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Policy($limits, $times, $unit);
    }

    public static function invalidRules(): iterable
    {
        yield ['day|1', ''];
        yield ['day|1|1|0', ''];
        yield ['day|1|1|1,1', ''];
        yield ["day|1|1|1,2\nday|1|1|2,3", ''];
        yield ['09:00-08:00|1|1', ''];
        yield ['09:00-24:00|1|1', ''];
        yield ['day|1.00001|1', ''];
        yield ['day|1.0|1.5', ''];
        yield ['day|-1|1', ''];
        yield ['day|9223373|1', ''];
        yield ['', "*|0\n*|1"];
        yield ['', "BOX*|0\nBOX*|1"];
        yield ['', "BOX|1\nBOX|0"];
        yield ['', 'BOX*LARGE|1'];
        yield ['', 'ABC|-1'];
        yield ['', 'ABC|99999999999999999999'];
        yield ['', str_repeat("BOX|1\n", 501)];
        yield ['', '', 'oz'];
    }

    public function testRejectsAnImpossibleDate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Policy('day|20|30', ''))->dayLimits('2026-02-30');
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Workload;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class WorkloadTest extends TestCase
{
    private const DATE = '2027-01-04';
    private const MORNING = '09:00-12:00';
    private const AFTERNOON = '14:00-17:00';

    private function day(array $ids = [self::MORNING, self::AFTERNOON], string $reason = ''): array
    {
        return [['date' => self::DATE, 'slots' => array_map(static fn ($id) => ['id' => $id], $ids), 'reason' => $reason]];
    }

    public function testExactFitsAreKeptAndCountedIndependentlyWithoutExposingUsage(): void
    {
        $policy = new Policy("day|6|80\n09:00-12:00|3|70\n14:00-17:00|6|35", "*|10\nBOX-*|10");
        $request = (new Workload($policy, 'kgs'))->example('1', ['BOX-2'], null);
        $counts = [self::DATE => [
            'load' => ['mass' => 5 * Demand::MASS_SCALE, 'minutes' => 60],
            'window_load' => [
                self::MORNING => ['mass' => 2 * Demand::MASS_SCALE, 'minutes' => 40],
                self::AFTERNOON => ['mass' => 3 * Demand::MASS_SCALE, 'minutes' => 20],
            ],
        ]];
        self::assertSame($this->day([self::MORNING]), $request->filter($this->day(), $counts));
        $counts[self::DATE]['load']['minutes']++;
        self::assertSame($this->day([], 'handling'), $request->filter($this->day(), $counts));
        $counts[self::DATE]['load']['mass']++;
        self::assertSame($this->day([], 'mass'), $request->filter($this->day(), $counts));
        self::assertSame($this->day([], 'closed'), $request->filter($this->day([], 'closed'), $counts));
    }

    public function testMissingMeasurementsBlockOnlyConstrainedResources(): void
    {
        $unknown = ['missing' => 1];
        $counts = [self::DATE => ['load' => $unknown, 'window_load' => [self::MORNING => $unknown]]];
        $request = new Workload(new Policy("09:00-12:00|2|", ''), 'kgs');
        self::assertSame($this->day([self::AFTERNOON]), $request->filter($this->day(), $counts));
        self::assertSame($this->day([], 'capacity_review'), $request->filter($this->day([self::MORNING]), $counts));
        $daily = new Workload(new Policy("day||120", ''), 'kgs');
        self::assertSame($this->day([], 'capacity_review'), $daily->filter($this->day(['']), $counts));
        self::assertSame($this->day(), $daily->filter($this->day(), []));
    }

    public function testDateOnlyDoesNotConsumeATimedAllowance(): void
    {
        $request = (new Workload(new Policy("*|1|5\nday|10|100", ''), 'kgs'))->example('2', [], '20');
        self::assertSame($this->day(['']), $request->filter($this->day(['']), []));
        self::assertSame($this->day([], 'mass'), $request->filter($this->day(), []));
        self::assertSame($this->day([], 'handling'), $request->example('1', [], '6')->filter($this->day(), []));
    }

    public function testExistingCommitmentRetainsBothMeasurementsWhenPolicyChanges(): void
    {
        $order = (new ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->setData([Workload::MASS => '453592370000', Workload::MINUTES => '0']);
        $request = new Workload(new Policy('day|4|120', '*|45', 'lbs'), 'kgs');
        $measured = $request->forOrder($order);
        self::assertSame([Workload::MASS => 453592370000, Workload::MINUTES => 0], $measured->snapshot());
        self::assertSame('1', $measured->policy->formatMass($measured->demand->mass));
    }

    public function testPreviewUsesStoreUnitAndExplicitMinutesOverrideSkuRules(): void
    {
        $request = new Workload(new Policy('day|1|25', "*|5\nBOX|10"), 'lbs');
        $demand = $request->example('2', ['BOX', 'BOX'], null)->demand;
        self::assertSame(907184740000, $demand->mass);
        self::assertSame(25, $demand->minutes);
        self::assertSame(0, $request->example('0', ['BOX'], '0')->demand->minutes);
    }

    #[DataProvider('invalidNumbers')]
    public function testInvalidPreviewNumbersAreRejected(string $weight, ?string $minutes): void
    {
        $request = new Workload(new Policy('day|1|25', ''), 'kgs');
        $this->expectException(InvalidArgumentException::class);
        $request->example($weight, [], $minutes);
    }

    public static function invalidNumbers(): iterable
    {
        yield ['-1', null];
        yield ['0.00001', null];
        yield ['1', '1.5'];
        yield ['1', '-5'];
        yield ['1', '1e9'];
    }
}

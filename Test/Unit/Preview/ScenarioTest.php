<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Preview;

use DateTimeImmutable;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Preview\Scenario;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScenarioTest extends TestCase
{
    private const RULES = [
        'methods' => 'local_standard, local_next',
        'routes' => 'local_standard|US|78|1|1,2,3,4|09:00,14:00|16:00',
        'products' => 'POT-*|3',
        'group_schedules' => "0|1|1,3,5|09:00|15:00\n2|2|2,4|14:00|13:00",
        'item_schedules' => "POT-*|1|2,3,4,5|*|14:00\nCAKE|1|3,5|09:00",
    ];
    private const SAMPLE = [
        'method' => 'local_standard', 'group' => '2', 'country' => 'us', 'postcode' => '78 701',
        'skus' => "POT-R\nPOT-R",
    ];

    private function base(): Schedule
    {
        return Schedule::fromArray([
            'weekdays' => '1,2,3,4,5', 'blackouts' => '01-01', 'slots' => "09:00-11:00\n14:00-16:00",
            'lead_days' => 0, 'horizon' => 15, 'cutoff' => '', 'day_limit' => 5, 'weekday_limits' => '4|1',
            'special_dates' => '2027-01-07|2|14:00-15:00',
        ]);
    }

    public function testAllPoliciesAndDateOverridesUseOneEffectiveSchedule(): void
    {
        $scenario = Scenario::create($this->base(), self::RULES, self::SAMPLE);
        self::assertSame(['POT-R', 'POT-R'], $scenario->skus);
        self::assertSame([
            'lead' => 3, 'cutoff' => '13:00', 'weekdays' => [2, 4], 'starts' => ['14:00'],
            'conflict' => false, 'destination_incomplete' => false,
        ], $scenario->summary);
        $days = array_column((new Calendar())->days(
            $scenario->schedule, new DateTimeImmutable('2026-12-28T12:00:00Z')
        ), null, 'date');
        self::assertSame('blackout', $days['2027-01-01']['reason']);
        self::assertSame('route', $days['2027-01-04']['reason']);
        self::assertSame(['14:00-16:00'], array_column($days['2027-01-05']['slots'], 'id'));
        self::assertSame([['id' => '14:00-15:00', 'limit' => 0]], $days['2027-01-07']['slots']);
        self::assertSame(1, $scenario->schedule->onDate('2026-12-31')->dayLimit);
        self::assertSame(2, $scenario->schedule->onDate('2027-01-07')->dayLimit);
    }

    public function testImpossibleGroupAndSkuCombinationDoesNotOfferFallbackDates(): void
    {
        $sample = ['skus' => 'CAKE'] + self::SAMPLE;
        $scenario = Scenario::create($this->base(), self::RULES, $sample);
        self::assertTrue($scenario->summary['conflict']);
        self::assertSame([], $scenario->summary['starts']);
        $days = (new Calendar())->days($scenario->schedule, new DateTimeImmutable('2026-12-28T12:00:00Z'));
        self::assertContains('incompatible', array_column($days, 'reason'));
        self::assertSame([], array_filter(array_column($days, 'slots')));
        $guest = Scenario::create($this->base(), self::RULES, ['group' => '0'] + $sample);
        self::assertSame([3], $guest->summary['weekdays']);
        self::assertSame(['09:00'], $guest->summary['starts']);
    }

    #[DataProvider('invalidSamples')]
    public function testRejectsInvalidSamplesBeforeSimulation(array $overrides): void
    {
        $this->expectException(LocalizedException::class);
        Scenario::create($this->base(), self::RULES, $overrides + self::SAMPLE);
    }

    public static function invalidSamples(): iterable
    {
        yield [['method' => 'unknown_method']];
        yield [['group' => '2.0']];
        yield [['group' => '4294967296']];
        yield [['postcode' => '<invalid>']];
        yield [['postcode' => '1000', 'country' => '']];
        yield [['skus' => ['A']]];
        yield [['skus' => str_repeat("A\n", 101)]];
        yield [['skus' => str_repeat('A', 65)]];
    }
}

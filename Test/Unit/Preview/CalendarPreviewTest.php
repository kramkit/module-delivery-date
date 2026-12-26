<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Preview;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Preview\BookingImpact;
use KramKit\DeliveryDate\Model\Preview\CalendarPreview;
use KramKit\DeliveryDate\Model\Preview\Settings;
use KramKit\DeliveryDate\Model\Preview\Stores;
use PHPUnit\Framework\TestCase;

final class CalendarPreviewTest extends TestCase
{
    public function testPreviewUsesStoreClockDraftCutoffAndExistingBookingsBeyondDraftHorizon(): void
    {
        $fields = ['cutoff' => ['value' => '08:00'], 'horizon' => ['value' => '5']];
        $base = $this->settings([
            'horizon' => '12',
            'day_limit' => '6',
            'slots' => "09:00-12:00|3\n12:00-14:00",
        ]);
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('resolve')->with('stores', 4, $fields)->willReturn([
            'saved' => $base,
            'proposed' => ['cutoff' => '08:00', 'horizon' => '5', 'blackouts' => '2027-01-06'] + $base,
            'overrides' => [],
        ]);
        $counts = $this->createMock(Capacity::class);
        $counts->expects(self::never())->method('withHolds');
        $counts->expects(self::once())->method('counts')->with(4, '2026-12-29', '2027-03-28')->willReturn([
            '2026-12-30' => ['total' => 5, 'slots' => ['09:00-12:00' => 3, '12:00-14:00' => 2]],
            '2026-12-31' => ['total' => 6, 'slots' => ['09:00-12:00' => 3, '12:00-14:00' => 3]],
            '2027-01-06' => ['total' => 2, 'slots' => ['09:00-12:00' => 2]],
        ]);
        $preview = new CalendarPreview(
            $settings,
            $this->config(4, 4),
            $counts,
            new Calendar(),
            new BookingImpact(),
            $this->createStub(Stores::class)
        );

        $actual = $preview->execute('stores', 4, 4, $fields, new DateTimeImmutable('2026-12-28T23:30:00Z'));

        self::assertSame('2026-12-29 08:30', $actual['now']);
        self::assertSame([
            ['date' => '2026-12-29', 'reason' => 'cutoff', 'booked' => 0, 'holds' => 0, 'remaining' => 6, 'windows' => [], 'special_date' => false],
            [
                'date' => '2026-12-30',
                'reason' => 'available',
                'booked' => 5, 'holds' => 0,
                'remaining' => 1,
                'windows' => [['id' => '12:00-14:00', 'remaining' => '1', 'holds' => 0]],
                'special_date' => false,
            ],
            ['date' => '2026-12-31', 'reason' => 'day_full', 'booked' => 6, 'holds' => 0, 'remaining' => 0, 'windows' => [], 'special_date' => false],
        ], array_slice($actual['days'], 0, 3));
        self::assertCount(5, $actual['days']);
        self::assertSame([
            ['date' => '2027-01-06', 'closed' => 2, 'changed_windows' => 0, 'daily_excess' => 0, 'window_excess' => 0],
        ], $actual['impact']);
    }

    public function testMemberPreviewUsesSavedOwnerCalendarAndMemberEnabledState(): void
    {
        $fields = ['enabled' => ['value' => '0'], 'slots' => ['value' => '12:00-16:00']];
        $base = $this->settings(['slots' => '09:00-12:00']);
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::exactly(2))->method('resolve')->willReturnMap([
            ['stores', 1, [], array_keys($base), ['saved' => $base, 'proposed' => $base, 'overrides' => []]],
            ['stores', 4, $fields, ['enabled'], [
                'saved' => ['enabled' => '1'],
                'proposed' => ['enabled' => '0'],
                'overrides' => [],
            ]],
        ]);
        $counts = $this->createMock(Capacity::class);
        $counts->expects(self::once())->method('counts')->with(1, '2026-12-29', '2027-03-28')->willReturn([]);
        $stores = $this->createStub(Stores::class);
        $stores->method('options')->willReturn([4 => 'Tokyo']);
        $stores->method('name')->willReturn('Fleet Owner');
        $preview = new CalendarPreview($settings, $this->config(4, 1), $counts, new Calendar(), new BookingImpact(), $stores);

        $actual = $preview->execute('stores', 4, 4, $fields, new DateTimeImmutable('2026-12-28T23:30:00Z'));

        self::assertFalse($actual['enabled']);
        self::assertFalse($actual['owner_edits_apply']);
        self::assertSame('Fleet Owner', $actual['owner']);
        self::assertSame([['id' => '09:00-12:00', 'remaining' => null, 'holds' => 0]], $actual['days'][0]['windows']);
    }

    public function testDraftSpecialDatesUseEffectiveCapacityAndReportChangesToExistingBookings(): void
    {
        $base = $this->settings(['horizon' => '4', 'slots' => "09:00-11:00\n12:00-14:00"]);
        $fields = ['special_dates' => ['value' => "2027-01-09|3|date-only\n2027-01-11|2|09:00-11:00@1"]];
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('resolve')->with('stores', 4, $fields)->willReturn([
            'saved' => $base,
            'proposed' => ['special_dates' => $fields['special_dates']['value']] + $base,
            'overrides' => [],
        ]);
        $counts = $this->createStub(Capacity::class);
        $counts->method('counts')->willReturn([
            '2027-01-11' => ['total' => 4, 'slots' => ['09:00-11:00' => 2, '12:00-14:00' => 2]],
        ]);
        $preview = new CalendarPreview(
            $settings,
            $this->config(4, 4),
            $counts,
            new Calendar(),
            new BookingImpact(),
            $this->createStub(Stores::class)
        );

        $actual = $preview->execute('stores', 4, 4, $fields, new DateTimeImmutable('2027-01-08T23:30:00Z'));

        self::assertSame([
            'date' => '2027-01-09',
            'reason' => 'available',
            'booked' => 0, 'holds' => 0,
            'remaining' => 3,
            'windows' => [['id' => '', 'remaining' => '3', 'holds' => 0]],
            'special_date' => true,
        ], $actual['days'][0]);
        self::assertSame([
            'date' => '2027-01-11',
            'reason' => 'day_full',
            'booked' => 4, 'holds' => 0,
            'remaining' => 0,
            'windows' => [],
            'special_date' => true,
        ], $actual['days'][2]);
        self::assertSame([
            ['date' => '2027-01-11', 'closed' => 0, 'changed_windows' => 2, 'daily_excess' => 2, 'window_excess' => 1],
        ], $actual['impact']);
    }

    public function testDraftLoadFiltersTheExampleAndFlagsExistingExcessBeyondTheHorizon(): void
    {
        $base = $this->settings(['slots' => "09:00-12:00|5\n14:00-17:00|5"]);
        $draft = ['load_limits' => "day|6|80\n09:00-12:00|3|70\n14:00-17:00|6|35", 'handling_times' => '*|10'];
        $settings = $this->createStub(Settings::class);
        $settings->method('resolve')->willReturn(['saved' => $base, 'proposed' => $draft + $base, 'overrides' => []]);
        $counts = $this->createMock(Capacity::class);
        $counts->expects(self::once())->method('counts')
            ->with(4, '2027-01-04', '2027-04-03', null, true)->willReturn([
                '2027-01-04' => [
                    'total' => 1, 'slots' => ['09:00-12:00' => 1],
                    'load' => ['mass' => 907184740000, 'minutes' => 30],
                    'window_load' => ['09:00-12:00' => ['mass' => 907184740000, 'minutes' => 30]],
                ],
                '2027-01-05' => ['total' => 1, 'slots' => ['09:00-12:00' => 1], 'load' => ['missing' => 1]],
                '2027-01-11' => [
                    'total' => 2, 'slots' => ['14:00-17:00' => 2],
                    'load' => ['mass' => 3175146590000, 'minutes' => 40],
                    'window_load' => ['14:00-17:00' => ['mass' => 3175146590000, 'minutes' => 40]],
                ],
            ]);
        $config = $this->config(4, 4);
        $config->expects(self::once())->method('unit')->with(4)->willReturn('lbs');
        $preview = new CalendarPreview(
            $settings, $config, $counts, new Calendar(), new BookingImpact(), $this->createStub(Stores::class)
        );
        $actual = $preview->execute(
            'stores', 4, 4, [], new DateTimeImmutable('2027-01-03T21:00:00Z'), ['weight' => '2', 'minutes' => '']
        );
        self::assertSame('lb', $actual['load_unit']);
        self::assertSame(10, $actual['sample_minutes']);
        self::assertSame([['id' => '14:00-17:00', 'remaining' => '5', 'holds' => 0]], $actual['days'][0]['windows']);
        self::assertSame('capacity_review', $actual['days'][1]['reason']);
        self::assertSame([
            ['date' => '2027-01-05', 'slot' => '', 'dimension' => 'missing', 'used' => '1', 'limit' => null],
            ['date' => '2027-01-11', 'slot' => '', 'dimension' => 'mass', 'used' => '7', 'limit' => '6'],
            ['date' => '2027-01-11', 'slot' => '14:00-17:00', 'dimension' => 'mass', 'used' => '7', 'limit' => '6'],
            ['date' => '2027-01-11', 'slot' => '14:00-17:00', 'dimension' => 'minutes', 'used' => '40', 'limit' => '35'],
        ], $actual['load_warnings']);
    }

    public function testInvalidSampleCannotFallBackToAnEmptyShipment(): void
    {
        $base = $this->settings(['load_limits' => 'day|5|30']);
        $settings = $this->createStub(Settings::class);
        $settings->method('resolve')->willReturn(['saved' => $base, 'proposed' => $base, 'overrides' => []]);
        $counts = $this->createMock(Capacity::class);
        $counts->expects(self::never())->method('counts');
        $config = $this->config(4, 4);
        $config->method('unit')->willReturn('kgs');
        $preview = new CalendarPreview(
            $settings, $config, $counts, new Calendar(), new BookingImpact(), $this->createStub(Stores::class)
        );
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $preview->execute('stores', 4, 4, [], sample: ['minutes' => '1.5']);
    }

    public function testHoldsReduceAvailabilityWithoutBecomingBookingImpactsOrWorkloadWarnings(): void
    {
        $base = $this->settings([
            'day_limit' => '3', 'slots' => '09:00-12:00|3', 'load_limits' => 'day|2|30',
        ]);
        $settings = $this->createStub(Settings::class);
        $settings->method('resolve')->willReturn([
            'saved' => $base, 'proposed' => ['day_limit' => '2'] + $base, 'overrides' => [],
        ]);
        $booked = ['2027-01-04' => ['total' => 1, 'slots' => ['09:00-12:00' => 1]]];
        $occupied = [
            '2027-01-04' => [
                'total' => 2, 'slots' => ['09:00-12:00' => 2],
                'load' => ['mass' => 3000000000000, 'minutes' => 40],
            ],
            '2027-01-05' => ['total' => 1, 'slots' => ['09:00-12:00' => 1]],
        ];
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::once())->method('counts')
            ->with(4, '2027-01-04', '2027-04-03', null, true)->willReturn($booked);
        $capacity->expects(self::once())->method('withHolds')
            ->with($booked, 4, '2027-01-04', '2027-04-03', true)->willReturn($occupied);
        $config = $this->config(4, 4);
        $config->method('holdMinutes')->with(4)->willReturn(10);
        $config->method('unit')->willReturn('kg');
        $preview = new CalendarPreview(
            $settings, $config, $capacity, new Calendar(), new BookingImpact(), $this->createStub(Stores::class)
        );
        $actual = $preview->execute('stores', 4, 4, [], new DateTimeImmutable('2027-01-03T21:00:00Z'));
        self::assertSame(1, $actual['days'][0]['booked']);
        self::assertSame(1, $actual['days'][0]['holds']);
        self::assertSame(0, $actual['days'][0]['remaining']);
        self::assertSame('day_full', $actual['days'][0]['reason']);
        self::assertSame(0, $actual['days'][1]['booked']);
        self::assertSame(1, $actual['days'][1]['holds']);
        self::assertSame([['id' => '09:00-12:00', 'remaining' => '1', 'holds' => 1]], $actual['days'][1]['windows']);
        self::assertSame([], $actual['impact']);
        self::assertSame([], $actual['load_warnings']);
    }

    private function settings(array $fields): array
    {
        return array_replace([
            'enabled' => '1',
            'weekdays' => '1,2,3,4,5',
            'blackouts' => '',
            'slots' => '',
            'lead_days' => '0',
            'horizon' => '2',
            'cutoff' => '',
            'day_limit' => '0',
            'special_dates' => '',
            'weekday_limits' => '',
            'load_limits' => '',
            'handling_times' => '',
        ], $fields);
    }

    private function config(int $storeId, int $ownerId): Config
    {
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('owner')->with($storeId)->willReturn($ownerId);
        $config->expects(self::once())->method('timezone')->with($ownerId)->willReturn(new DateTimeZone('Asia/Tokyo'));

        return $config;
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Console;

use DateTimeZone;
use KramKit\DeliveryDate\Console\Preview;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreIsInactiveException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PreviewTest extends TestCase
{
    private const OPTIONS = ['--store' => 'japan', '--method' => 'flatrate_flatrate'];

    public function testPreviewsStoreLocalHorizonAndEffectiveRemainingCapacity(): void
    {
        $schedule = $this->schedule([
            'day_limit' => 6,
            'blackouts' => '2026-12-30',
            'slots' => "07:30-08:00\n09:00-12:00|3\n12:00-14:00\n14:00-16:00|1",
        ]);
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::once())->method('counts')->with(4, '2026-12-29', '2026-12-31')->willReturn([
            '2026-12-29' => ['total' => 4, 'slots' => ['09:00-12:00' => 2, '14:00-16:00' => 1]],
            '2026-12-31' => ['total' => 6, 'slots' => []],
        ]);
        $command = new Preview($this->stores(), $this->config($schedule), $capacity, new Calendar());
        $tester = new CommandTester($command);

        self::assertSame('kramkit:delivery:preview', $command->getName());
        self::assertSame(Command::SUCCESS, $tester->execute(self::OPTIONS + ['--at' => '2026-12-28T23:30:00Z']));
        $display = $tester->getDisplay();

        self::assertStringContainsString('Store japan | Shipping method flatrate_flatrate', $display);
        self::assertStringContainsString('Store clock 2026-12-29T08:30:00+09:00 (Asia/Tokyo)', $display);
        self::assertMatchesRegularExpression('/2026-12-29\s*\|\s*Available\s*\|\s*4 \/ 6/', $display);
        self::assertMatchesRegularExpression('/2026-12-30\s*\|\s*Delivery blackout\s*\|\s*0 \/ 6/', $display);
        self::assertMatchesRegularExpression('/2026-12-31\s*\|\s*Daily capacity reached\s*\|\s*6 \/ 6/', $display);
        self::assertStringContainsString('09:00-12:00 (1 remaining)', $display);
        self::assertStringContainsString('12:00-14:00 (2 remaining)', $display);
        self::assertStringNotContainsString('07:30-08:00', $display);
        self::assertStringNotContainsString('14:00-16:00', $display);
    }

    public function testReportsDateOnlyAndUnlimitedCapacity(): void
    {
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::once())->method('counts')->with(4, '2026-12-29', '2026-12-29')->willReturn([]);
        $config = $this->config($this->schedule(['horizon' => 1]));
        $tester = new CommandTester(new Preview($this->stores(), $config, $capacity, new Calendar()));

        self::assertSame(Command::SUCCESS, $tester->execute(self::OPTIONS + ['--at' => '2026-12-29T08:30+09:00']));
        self::assertStringContainsString('0 / unlimited', $tester->getDisplay());
        self::assertStringContainsString('Date only (unlimited)', $tester->getDisplay());
    }

    public function testIneligibleShippingMethodDoesNotReadScheduleOrCounts(): void
    {
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('timezone')->with(4)->willReturn(new DateTimeZone('Asia/Tokyo'));
        $config->expects(self::once())->method('eligible')->with(4, 'flatrate_flatrate')->willReturn(false);
        $config->expects(self::never())->method('schedule');
        $tester = new CommandTester(new Preview($this->stores(), $config, $this->unreadCapacity(), new Calendar()));

        self::assertSame(Command::SUCCESS, $tester->execute(self::OPTIONS));
        self::assertStringContainsString('(Asia/Tokyo)', $tester->getDisplay());
        self::assertStringContainsString('unavailable for this shipping method', $tester->getDisplay());
    }

    public function testInvalidScheduleFailsWithoutReadingCountsOrExposingSettings(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('timezone')->willReturn(new DateTimeZone('Asia/Tokyo'));
        $config->method('eligible')->willReturn(true);
        $config->expects(self::once())->method('schedule')->with(4)->willThrowException(
            new LocalizedException(new Phrase('Specific invalid configuration value'))
        );
        $tester = new CommandTester(new Preview($this->stores(), $config, $this->unreadCapacity(), new Calendar()));

        self::assertSame(Command::FAILURE, $tester->execute(self::OPTIONS));
        self::assertStringContainsString('Review the delivery schedule settings', $tester->getDisplay());
        self::assertStringNotContainsString('Specific invalid configuration value', $tester->getDisplay());
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsMalformedInputBeforeLoadingStore(array $options, string $message): void
    {
        $stores = $this->createMock(StoreRepositoryInterface::class);
        $stores->expects(self::never())->method('getActiveStoreByCode');
        $config = $this->createStub(Config::class);
        $tester = new CommandTester(new Preview($stores, $config, $this->unreadCapacity(), new Calendar()));

        self::assertSame(Command::INVALID, $tester->execute($options));
        self::assertStringContainsString($message, $tester->getDisplay());
    }

    public static function invalidOptions(): array
    {
        return [
            'missing store' => [['--method' => 'flatrate_flatrate'], 'with --store'],
            'store id' => [['--store' => '4'] + self::OPTIONS, 'with --store'],
            'missing method' => [['--store' => 'japan'], 'with --method'],
            'malformed method' => [['--method' => 'flatrate'] + self::OPTIONS, 'with --method'],
            'missing offset' => [self::OPTIONS + ['--at' => '2026-12-28T20:00:00'], 'explicit UTC offset'],
            'invalid date' => [self::OPTIONS + ['--at' => '2026-02-29T20:00:00Z'], 'explicit UTC offset'],
            'invalid hour' => [self::OPTIONS + ['--at' => '2026-12-28T24:00:00Z'], 'explicit UTC offset'],
            'invalid offset' => [self::OPTIONS + ['--at' => '2026-12-28T20:00:00+09:60'], 'explicit UTC offset'],
        ];
    }

    #[DataProvider('unavailableStores')]
    public function testRejectsUnknownInactiveOrAdminStore(?LocalizedException $error): void
    {
        $stores = $this->createMock(StoreRepositoryInterface::class);
        $lookup = $stores->expects(self::once())->method('getActiveStoreByCode')->with('japan');
        if ($error === null) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn(0);
            $lookup->willReturn($store);
        } else {
            $lookup->willThrowException($error);
        }
        $config = $this->createMock(Config::class);
        $config->expects(self::never())->method('timezone');
        $tester = new CommandTester(new Preview($stores, $config, $this->unreadCapacity(), new Calendar()));

        self::assertSame(Command::INVALID, $tester->execute(self::OPTIONS));
        self::assertStringContainsString('active storefront', $tester->getDisplay());
    }

    public static function unavailableStores(): array
    {
        return [
            'unknown' => [new NoSuchEntityException(new Phrase('Unknown store'))],
            'inactive' => [new StoreIsInactiveException(new Phrase('Inactive store'))],
            'admin' => [null],
        ];
    }

    private function schedule(array $settings): Schedule
    {
        return Schedule::fromArray($settings + [
            'weekdays' => '1,2,3,4,5',
            'blackouts' => '',
            'slots' => '',
            'lead_days' => 0,
            'horizon' => 3,
            'cutoff' => '',
            'day_limit' => 0,
        ]);
    }

    private function stores(): StoreRepositoryInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn('4');
        $stores = $this->createMock(StoreRepositoryInterface::class);
        $stores->expects(self::once())->method('getActiveStoreByCode')->with('japan')->willReturn($store);
        return $stores;
    }

    private function config(Schedule $schedule): Config
    {
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('timezone')->with(4)->willReturn(new DateTimeZone('Asia/Tokyo'));
        $config->expects(self::once())->method('eligible')->with(4, 'flatrate_flatrate')->willReturn(true);
        $config->expects(self::once())->method('schedule')->with(4)->willReturn($schedule);
        return $config;
    }

    private function unreadCapacity(): Capacity
    {
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::never())->method('counts');
        return $capacity;
    }
}

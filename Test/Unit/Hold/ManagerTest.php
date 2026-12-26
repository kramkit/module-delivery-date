<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Hold;

use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\DayLock;
use KramKit\DeliveryDate\Model\Hold\Manager;
use KramKit\DeliveryDate\Model\Hold\Storage;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Selection;
use KramKit\DeliveryDate\Model\Workload;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

final class ManagerTest extends TestCase
{
    private const DATE = '2027-01-11';
    private const SLOT = '09:00-12:00';

    #[DataProvider('limits')]
    public function testReservesOnlyCapacityConstrainedOnTheChosenDate(
        int $minutes,
        int $dayLimit,
        string $slots,
        string $slot,
        string $limits,
        bool $expected
    ): void {
        $storage = $this->createMock(Storage::class);
        $load = $limits ? new Workload(new Policy($limits, ''), 'kgs') : null;
        $schedule = Schedule::fromArray([
            'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 0, 'horizon' => 30, 'cutoff' => '',
            'day_limit' => $dayLimit, 'blackouts' => '', 'slots' => $slots,
        ]);
        $storage->expects($expected ? self::once() : self::never())->method('put')
            ->with(54, 3, self::DATE, $slot, $load, $minutes)->willReturn(time() + 30);
        $storage->expects(!$expected && $minutes ? self::once() : self::never())->method('release')->with(54);
        $manager = new Manager($this->config($minutes), $storage, $this->createStub(DayLock::class), new NullLogger());
        $choice = Selection::fromInput(self::DATE, $slot, '', true, false);
        $seconds = $manager->record($this->quote(), $choice, $schedule, $load);
        self::assertSame($expected, $seconds > 0);
        self::assertLessThanOrEqual(30, $seconds);
    }

    public static function limits(): iterable
    {
        yield 'off' => [0, 1, '', '', '', false];
        yield 'date only' => [5, 1, '', '', '', true];
        yield 'unlimited' => [5, 0, '', '', '', false];
        yield 'window quota' => [5, 0, self::SLOT . '|1', self::SLOT, '', true];
        yield 'other window quota' => [5, 0, self::SLOT . "\n13:00-15:00|2", self::SLOT, '', false];
        yield 'weight only' => [5, 0, '', '', 'day|1|', true];
        yield 'time only' => [5, 0, self::SLOT, self::SLOT, self::SLOT . '||15', true];
        yield 'other window time' => [5, 0, self::SLOT, self::SLOT, '13:00-15:00||15', false];
    }

    public function testTimeLeftRequiresTheSavedMethodAndOnlyReadsStorage(): void
    {
        $storage = $this->createMock(Storage::class);
        $storage->expects(self::never())->method('put');
        $storage->expects(self::once())->method('expiry')->with(54, 3, self::DATE, self::SLOT, null)
            ->willReturn(time() + 15);
        $manager = new Manager($this->config(10), $storage, $this->createStub(DayLock::class), new NullLogger());
        $choice = Selection::fromInput(self::DATE, self::SLOT, '', true, false);
        $quote = $this->quote();
        self::assertSame(0, $manager->remaining($quote, 'other', $choice));
        self::assertGreaterThan(0, $manager->remaining($quote, 'carrier_service', $choice));
    }

    public function testDisabledOrEmptyChoicesDoNotLockADay(): void
    {
        $locks = $this->createMock(DayLock::class);
        $locks->expects(self::never())->method('execute');
        foreach ([[0, self::DATE], [3, ''], [5, 'invalid']] as [$minutes, $date]) {
            $manager = new Manager($this->config($minutes), $this->createStub(Storage::class), $locks, new NullLogger());
            self::assertSame(12, $manager->guard(3, $date, static fn (): int => 12));
        }
    }

    public function testGuardSpansTheWholeSaveCallback(): void
    {
        $locks = $this->createMock(DayLock::class);
        $locks->expects(self::once())->method('execute')->with(3, self::DATE, self::isCallable())
            ->willReturnCallback(static fn (int $store, string $date, callable $action): string => '[' . $action() . ']');
        $manager = new Manager($this->config(3), $this->createStub(Storage::class), $locks, new NullLogger());
        self::assertSame('[saved]', $manager->guard(3, self::DATE, static fn (): string => 'saved'));
    }

    public function testCleanupFailureCannotPromptAnotherPayment(): void
    {
        $storage = $this->createMock(Storage::class);
        $storage->expects(self::once())->method('release')->with(54)->willThrowException(new RuntimeException('Busy'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $manager = new Manager($this->config(3), $storage, $this->createStub(DayLock::class), $logger);
        $manager->converted($this->quote());
    }

    private function config(int $minutes): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('holdMinutes')->willReturn($minutes);
        return $config;
    }

    private function quote(): Quote
    {
        $address = $this->createStub(Address::class);
        $address->method('getShippingMethod')->willReturn('carrier_service');
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(54);
        $quote->method('getStoreId')->willReturn(3);
        $quote->method('getShippingAddress')->willReturn($address);
        return $quote;
    }
}

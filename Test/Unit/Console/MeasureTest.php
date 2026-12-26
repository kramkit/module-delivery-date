<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Console;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Console\Measure;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\MeasureBookings;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MeasureTest extends TestCase
{
    private function tester(MeasureBookings $bookings): CommandTester
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(5);
        $stores = $this->createStub(StoreRepositoryInterface::class);
        $stores->method('getActiveStoreByCode')->willReturn($store);
        $config = $this->createStub(Config::class);
        $config->method('timezone')->willReturn(new DateTimeZone('UTC'));
        return new CommandTester(new Measure($stores, $config, $bookings));
    }

    public function testPreviewIsReadOnlyAndSelectsUpcomingNinetyDays(): void
    {
        $bookings = $this->createMock(MeasureBookings::class);
        $bookings->expects(self::once())->method('run')->willReturnCallback(
            static function (int $id, string $start, string $end, bool $save): array {
                self::assertSame(5, $id);
                self::assertFalse($save);
                self::assertSame((new DateTimeImmutable($start))->modify('+89 days')->format('Y-m-d'), $end);
                return [['date' => $start, 'id' => 55, 'mass' => '3 kgs', 'minutes' => 12, 'status' => 'preview']];
            }
        );
        $tester = $this->tester($bookings);
        self::assertSame(Command::SUCCESS, $tester->execute(['--store' => 'local']));
        self::assertStringContainsString('Preview only', $tester->getDisplay());
        self::assertStringContainsString('Order ID 55 | 3 kgs | 12 min | preview', $tester->getDisplay());
    }

    public function testApplyOnlyProcessesRequestedDateAndReportsChangedRows(): void
    {
        $date = (new DateTimeImmutable('tomorrow', new DateTimeZone('UTC')))->format('Y-m-d');
        $bookings = $this->createMock(MeasureBookings::class);
        $bookings->expects(self::once())->method('run')->with(5, $date, $date, true)
            ->willReturn([['date' => $date, 'id' => 55, 'status' => 'changed']]);
        $tester = $this->tester($bookings);
        self::assertSame(Command::FAILURE, $tester->execute(['--store' => 'local', '--date' => $date, '--apply' => true]));
        self::assertStringContainsString('1 require a fresh review', $tester->getDisplay());
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidInputNeverWrites(array $options): void
    {
        $bookings = $this->createMock(MeasureBookings::class);
        $bookings->expects(self::never())->method('run');
        self::assertSame(Command::INVALID, $this->tester($bookings)->execute($options + ['--apply' => true]));
    }

    public static function invalidOptions(): iterable
    {
        yield [[]];
        yield [['--store' => 'bad code']];
        yield [['--store' => 'local', '--date' => '2027-02-30']];
        yield [['--store' => 'local', '--date' => '2000-01-01']];
        yield [['--store' => 'local', '--date' => '9999-01-01']];
    }
}

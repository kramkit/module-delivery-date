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
use KramKit\DeliveryDate\Model\DayLock;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Workload;
use KramKit\DeliveryDate\Plugin\PlaceOrder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class PlaceOrderTest extends TestCase
{
    #[DataProvider('outcomes')]
    public function testFinalCheckSpansPaymentAndPersistence(
        int $limit,
        int $used,
        bool $acquired,
        bool $paymentFails,
        string $expected
    ): void {
        $timezone = new DateTimeZone('UTC');
        $date = (new DateTimeImmutable('tomorrow', $timezone))->format('Y-m-d');
        $schedule = Schedule::fromArray([
            'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 0, 'horizon' => '3', 'cutoff' => '',
            'day_limit' => $limit, 'blackouts' => '', 'slots' => '09:00-12:00',
        ]);
        $config = $this->createStub(Config::class);
        $config->method('timezone')->willReturn($timezone);
        $config->method('forOrder')->willReturn($schedule);
        $config->method('owner')->willReturn(2);
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->setData(['store_id' => 4, 'kramkit_delivery_date' => $date, 'kramkit_delivery_slot' => '09:00-12:00']);
        $trace = [];
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturnCallback(
            static function (string $key, int $timeout) use (&$trace, $date, $acquired): bool {
                self::assertSame('kramkit_delivery_2_' . $date, $key);
                self::assertSame(5, $timeout);
                $trace[] = 'lock';
                return $acquired;
            }
        );
        $locks->method('unlock')->willReturnCallback(static function (string $key) use (&$trace, $date): bool {
            self::assertSame('kramkit_delivery_2_' . $date, $key);
            $trace[] = 'release';
            return true;
        });
        $capacity = $this->createStub(Capacity::class);
        $capacity->method('counts')->willReturnCallback(
            static function (int $id, string $from, string $through) use (&$trace, $used, $date): array {
                self::assertSame([4, $date, $date], [$id, $from, $through]);
                $trace[] = 'read';
                return [$date => ['total' => $used, 'slots' => []]];
            }
        );
        $availability = new Availability($config, new Calendar(), $capacity);
        $place = new PlaceOrder($config, $availability, new DayLock($config, $locks, new NullLogger()));
        $proceed = static function (Order $order) use (&$trace, $paymentFails): Order {
            $trace[] = 'place';
            if ($paymentFails) {
                throw new RuntimeException('Payment failed');
            }
            return $order;
        };
        try {
            self::assertSame($order, $place->aroundPlace($this->createStub(OrderManagementInterface::class), $proceed, $order));
            $trace[] = 'saved';
        } catch (LocalizedException) {
            $trace[] = 'rejected';
        } catch (RuntimeException $exception) {
            self::assertSame('Payment failed', $exception->getMessage());
            $trace[] = 'failed';
        }
        self::assertSame($expected, implode(' ', $trace));
    }

    public function testWeightAloneRequiresALockAndFreshOrderMeasurement(): void
    {
        $timezone = new DateTimeZone('UTC');
        $date = (new DateTimeImmutable('tomorrow', $timezone))->format('Y-m-d');
        $schedule = Schedule::fromArray([
            'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 0, 'horizon' => 3, 'cutoff' => '',
            'day_limit' => 0, 'blackouts' => '', 'slots' => '',
        ]);
        self::assertFalse($schedule->hasLimits());
        $config = $this->createStub(Config::class);
        $config->method('timezone')->willReturn($timezone);
        $config->method('forOrder')->willReturn($schedule);
        $config->method('owner')->willReturn(2);
        $config->method('workload')->willReturn(new Workload(new Policy('day|1|', '*|10'), 'kgs'));
        $item = (new \ReflectionClass(Order\Item::class))->newInstanceWithoutConstructor();
        $item->setData(['weight' => '1.0000', 'qty_ordered' => '1', 'sku' => 'BOX']);
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->setData([
            'store_id' => 4, 'kramkit_delivery_date' => $date, 'items' => [$item],
            Workload::MASS => 0, Workload::MINUTES => 0,
        ]);
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('kramkit_delivery_2_' . $date, 5)->willReturn(true);
        $locks->expects(self::once())->method('unlock')->with('kramkit_delivery_2_' . $date)->willReturn(true);
        $capacity = $this->createMock(Capacity::class);
        $capacity->expects(self::once())->method('counts')->with(4, $date, $date, null, true)
            ->willReturn([$date => ['total' => 1, 'slots' => ['' => 1], 'load' => ['mass' => 1]]]);
        $plugin = new PlaceOrder(
            $config, new Availability($config, new Calendar(), $capacity), new DayLock($config, $locks, new NullLogger())
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('no longer available');
        $plugin->aroundPlace($this->createStub(OrderManagementInterface::class), static function () {
            self::fail('The order should be rejected before payment.');
        }, $order);
    }

    public static function outcomes(): iterable
    {
        yield 'last place' => [2, 1, true, false, 'lock read place release saved'];
        yield 'already full' => [2, 2, true, false, 'lock read release rejected'];
        yield 'lock busy' => [1, 0, false, false, 'lock rejected'];
        yield 'payment failed' => [1, 0, true, true, 'lock read place release failed'];
        yield 'no limits' => [0, 0, true, false, 'place saved'];
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Recovery;

use DateTimeZone;
use KramKit\DeliveryDate\Model\AppointmentRevisionConflict;
use KramKit\DeliveryDate\Model\Availability;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\DayLock;
use KramKit\DeliveryDate\Model\Reschedule;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class RescheduleTest extends TestCase
{
    #[DataProvider('scenarios')]
    public function testMoveOrderAndRollbackBoundary(string $scenario, string $expected): void
    {
        $events = [];
        $config = $this->createStub(Config::class);
        $config->method('owner')->willReturn(2);
        $config->method('eligible')->willReturn(true);
        $config->method('timezone')->willReturn(new DateTimeZone('UTC'));
        $config->method('operation')->willReturnCallback(static fn (int $store): string => $store === 4 ? '1' : '0');
        $config->method('forOrder')->willReturn(Schedule::fromArray([
            'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 0, 'horizon' => 2, 'cutoff' => '',
            'day_limit' => 1, 'blackouts' => '', 'slots' => '',
        ]));
        $orders = $this->createStub(OrderFactory::class);
        $orders->method('create')->willReturnCallback(static function (): Order {
            $order = (new ReflectionClass(Order::class))->newInstanceWithoutConstructor();
            $order->setIdFieldName('entity_id');
            return $order;
        });
        $reader = $this->createStub(OrderResource::class);
        $reader->method('load')->willReturnCallback(
            static function (Order $order, int $id) use ($scenario, &$events): void {
                $events[] = 'load' . $id;
                $order->setData([
                    'entity_id' => $id, 'store_id' => $id === 10 ? 4 : 2,
                    'state' => $scenario === 'canceled' && $id === 15 ? Order::STATE_CANCELED : Order::STATE_NEW,
                    'kramkit_delivery_date' => '2099-02-01', 'kramkit_delivery_timezone' => 'UTC',
                    'kramkit_delivery_revision' => $scenario === 'stale' && $id === 15 ? 4 : 3,
                ]);
            }
        );
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db = $this->createStub(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchOne')->willReturn(false);
        foreach (['beginTransaction', 'fetchCol', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(static function () use (&$events, $method) {
                $events[] = $method;
                return $method === 'fetchCol' ? [10, 15] : null;
            });
        }
        $db->method('update')->willReturnCallback(static function (string $table, array $data) use (&$events): int {
            $events[] = $table;
            if ($table === 'sales_order') {
                self::assertSame(4, $data['kramkit_delivery_revision']);
            }
            return 1;
        });
        $db->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$events): int {
            self::assertSame('kramkit_delivery_change', $table);
            self::assertSame('admin', $data['actor']);
            self::assertSame(8, $data['actor_id']);
            self::assertSame('Winter closure', $data['reason']);
            $events[] = $data['notice'];
            return 1;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $availability = $this->createStub(Availability::class);
        $availability->method('assertAvailable')->willReturnCallback(
            static function ($store, $schedule, $date, $slot, $id) use ($scenario, &$events): void {
                $events[] = 'check' . $id;
                if ($id === 15 && $scenario === 'full') {
                    throw new LocalizedException(__('Full'));
                }
            }
        );
        $locks = $this->createStub(DayLock::class);
        $locks->method('executeMany')->willReturnCallback(
            static function (int $store, array $dates, callable $action) use (&$events): void {
                self::assertSame(2, $store);
                self::assertSame(['2099-02-03', '2099-02-02'], array_values($dates));
                $events[] = 'lock';
                try {
                    $action();
                } finally {
                    $events[] = 'release';
                }
            }
        );
        $service = new Reschedule($config, $availability, $locks, $resource, $orders, $reader);
        $common = ['slot' => '', 'new_slot' => '', 'revision' => 3];
        $plan = [
            'admin' => 8, 'expires' => time() + 60, 'store' => 2, 'owner' => 2, 'timezone' => 'UTC',
            'date' => '2099-02-01', 'moves' => [
                15 => ['date' => '2099-02-02', 'store_id' => 2, 'notify' => $scenario === 'notice'] + $common,
                10 => ['date' => '2099-02-03', 'store_id' => 4, 'notify' => true] + $common,
            ],
        ];
        try {
            $service->applyPlan($plan, 8, 'Winter closure');
        } catch (AppointmentRevisionConflict) {
            $events[] = 'conflict';
        } catch (LocalizedException) {
            $events[] = 'rejected';
        }
        self::assertSame(
            'lock beginTransaction fetchCol load10 check10 sales_order sales_order_grid pending load15 ' . $expected,
            implode(' ', $events)
        );
    }

    public static function scenarios(): iterable
    {
        yield ['success', 'check15 sales_order sales_order_grid off commit release'];
        yield ['stale', 'rollBack release conflict'];
        yield ['notice', 'rollBack release conflict'];
        yield ['canceled', 'rollBack release rejected'];
        yield ['full', 'check15 rollBack release rejected'];
    }
}

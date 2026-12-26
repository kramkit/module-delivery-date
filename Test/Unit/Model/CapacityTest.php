<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Hold\Storage;
use KramKit\DeliveryDate\Model\Fleet;
use KramKit\DeliveryDate\Model\Workload;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapacityTest extends TestCase
{
    #[DataProvider('descriptions')]
    public function testOnlyCompleteCachedOrderDescriptionsAllowWorkloadBooking(array $description, bool $ready): void
    {
        $sales = $this->createMock(AdapterInterface::class);
        $sales->expects(self::once())->method('describeTable')->with('prefix_sales_order')->willReturn($description);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::once())->method('getConnection')->with('sales')->willReturn($sales);
        $resource->expects(self::once())->method('getTableName')->with('sales_order', 'sales')->willReturn('prefix_sales_order');
        if (!$ready) {
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('Delivery capacity is being updated');
        }
        $capacity = new Capacity(
            $resource, $this->createStub(Fleet::class), $this->createStub(Config::class), $this->createStub(Storage::class)
        );
        $capacity->assertLoadColumns();
    }

    public function testNullAndEmptyAllDayGroupsContributeToTheSameBucket(): void
    {
        $query = $this->createStub(\Magento\Framework\DB\Select::class);
        foreach (['from', 'where', 'group', 'columns'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $db = $this->createStub(AdapterInterface::class);
        $db->method('select')->willReturn($query);
        $db->method('describeTable')->willReturn([Workload::MASS => [], Workload::MINUTES => []]);
        $base = ['kramkit_delivery_date' => '2027-01-06', 'mass' => 37, 'minutes' => 20];
        $db->method('fetchAll')->willReturn([
            ['used' => '2', 'kramkit_delivery_slot' => null, 'missing' => 1] + $base,
            ['used' => '1', 'kramkit_delivery_slot' => '', 'missing' => 0] + $base,
        ]);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn('sales_order');
        $fleet = $this->createStub(Fleet::class);
        $fleet->method('members')->willReturn([1, 2]);
        $capacity = new Capacity($resource, $fleet, $this->createStub(Config::class), $this->createStub(Storage::class));
        $counts = $capacity->counts(1, '2027-01-06', '2027-01-06', null, true);
        $allDay = $counts['2027-01-06'];
        self::assertSame(3, $allDay['total']);
        self::assertSame(['' => 3], $allDay['slots']);
        self::assertSame(['mass' => 74, 'minutes' => 40, 'missing' => 1], $allDay['load']);
        self::assertSame($allDay['load'], $allDay['window_load']['']);
    }

    public static function descriptions(): iterable
    {
        yield 'old cache' => [['entity_id' => []], false];
        yield 'missing weight' => [[Workload::MINUTES => []], false];
        yield 'missing minutes' => [[Workload::MASS => []], false];
        yield 'upgraded cache' => [[Workload::MINUTES => [], Workload::MASS => []], true];
    }
}

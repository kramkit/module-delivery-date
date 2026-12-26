<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Hold;

use KramKit\DeliveryDate\Cron\PurgeHolds;
use KramKit\DeliveryDate\Model\Fleet;
use KramKit\DeliveryDate\Model\Hold\Storage;
use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Workload;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;

final class StorageTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const DATE = '2027-01-18';
    private const WINDOW = '09:00-12:00';
    private const HOLD = 'prefix_kramkit_delivery_hold';

    public function testUpsertChangesSelectionWithoutExtendingAnActiveHold(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('insertOnDuplicate')->with(self::HOLD, [
            'quote_id' => 27,
            'store_id' => 3,
            'delivery_date' => self::DATE,
            'delivery_slot' => self::WINDOW,
            'mass' => 100,
            'minutes' => 15,
            'expires_at' => self::NOW + 600,
        ], [
            'store_id', 'delivery_date', 'delivery_slot', 'mass', 'minutes',
            'expires_at' => new \Zend_Db_Expr('IF(expires_at > 1800000000, LEAST(expires_at, 1800000600), 1800000600)'),
        ]);
        $query = $this->select();
        $db->method('select')->willReturn($query);
        $db->expects(self::once())->method('fetchOne')->with($query)->willReturn((string)(self::NOW + 240));
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('rollBack');

        $workload = new Workload(new Policy('', ''), 'kgs', new Demand(100, 15));
        $expiry = $this->storage($db)->put(27, 3, self::DATE, self::WINDOW, $workload, 10);
        self::assertSame(self::NOW + 240, $expiry);
        self::assertSame(['(quote_id = 27)'], $query->getPart(Select::WHERE));
        self::assertSame([[self::HOLD, 'expires_at', null]], $query->getPart(Select::COLUMNS));
    }

    public function testReadFailureRollsBackTheWrite(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($this->select());
        $db->method('fetchOne')->willReturn(false);
        $db->expects(self::once())->method('rollBack');
        $db->expects(self::never())->method('commit');

        $this->expectExceptionMessage('The delivery hold expiry could not be read.');
        $this->storage($db)->put(27, 3, self::DATE, '', null, 10);
    }

    public function testExpiryRequiresTheSameSelectionAndMeasuredDemand(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $query = $this->select();
        $db->method('select')->willReturn($query);
        $db->expects(self::once())->method('fetchOne')->with($query)->willReturn('1800000060');
        $workload = new Workload(new Policy('', ''), 'kgs', new Demand(0, 15));

        self::assertSame(1800000060, $this->storage($db)->expiry(27, 3, self::DATE, self::WINDOW, $workload));
        $this->assertActiveQuery($query);
        self::assertSame([
            'AND (h.quote_id = 27)', 'AND (h.store_id = 3)',
            "AND (h.delivery_date = '2027-01-18')", "AND (h.delivery_slot = '09:00-12:00')",
            'AND (h.mass = 0)', 'AND (h.minutes = 15)',
        ], array_slice($query->getPart(Select::WHERE), 2));
    }

    public function testExpiryWithUnmeasuredDemandRequiresBothValuesToBeNull(): void
    {
        $db = $this->createStub(AdapterInterface::class);
        $query = $this->select();
        $db->method('select')->willReturn($query);
        $db->method('fetchOne')->willReturn(false);

        self::assertNull($this->storage($db)->expiry(27, 3, self::DATE, '', null));
        $conditions = $query->getPart(Select::WHERE);
        self::assertSame(['AND (h.mass IS NULL)', 'AND (h.minutes IS NULL)'], array_slice($conditions, -2));
    }

    public function testMergeAddsHoldsToOrderTotalsByFleetDateAndWindow(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $query = $this->select();
        $db->method('select')->willReturn($query);
        $db->expects(self::once())->method('fetchAll')->with($query)->willReturn([
            ['delivery_date' => self::DATE, 'delivery_slot' => self::WINDOW, 'used' => '2',
                'mass' => '25', 'minutes' => '9', 'missing' => '1'],
            ['delivery_date' => self::DATE, 'delivery_slot' => '', 'used' => '1',
                'mass' => null, 'minutes' => null, 'missing' => '1'],
            ['delivery_date' => '2027-01-19', 'delivery_slot' => self::WINDOW, 'used' => '1',
                'mass' => '30', 'minutes' => '11', 'missing' => '0'],
        ]);
        $fleet = $this->createMock(Fleet::class);
        $fleet->expects(self::once())->method('members')->with(3)->willReturn([1, 3]);
        $bookedLoad = ['mass' => 50, 'minutes' => 17, 'missing' => 0];
        $counts = [self::DATE => [
            'total' => 1,
            'slots' => [self::WINDOW => 1],
            'load' => $bookedLoad,
            'window_load' => [self::WINDOW => $bookedLoad],
        ]];

        $result = $this->storage($db, $fleet)->merge($counts, 3, self::DATE, '2027-01-19', 27, true);
        $this->assertActiveQuery($query);
        self::assertSame([
            'AND (h.store_id IN (1, 3))', "AND (h.delivery_date >= '2027-01-18')",
            "AND (h.delivery_date <= '2027-01-19')", 'AND (h.quote_id <> 27)',
        ], array_slice($query->getPart(Select::WHERE), 2));
        self::assertSame(['h.delivery_date', 'h.delivery_slot'], $query->getPart(Select::GROUP));
        $aliases = array_column($query->getPart(Select::COLUMNS), 2);
        self::assertSame([null, null, 'used', 'mass', 'minutes', 'missing'], $aliases);
        self::assertSame([
            'total' => 4,
            'slots' => [self::WINDOW => 3, '' => 1],
            'load' => ['mass' => 75, 'minutes' => 26, 'missing' => 2],
            'window_load' => [
                self::WINDOW => ['mass' => 75, 'minutes' => 26, 'missing' => 1],
                '' => ['mass' => 0, 'minutes' => 0, 'missing' => 1],
            ],
        ], $result[self::DATE]);
        self::assertSame(['mass' => 30, 'minutes' => 11, 'missing' => 0], $result['2027-01-19']['load']);
    }

    public function testMergeWithoutWorkloadFetchesAndReturnsOnlyCounts(): void
    {
        $db = $this->createStub(AdapterInterface::class);
        $query = $this->select();
        $db->method('select')->willReturn($query);
        $db->method('fetchAll')->willReturn([['delivery_date' => self::DATE, 'delivery_slot' => '', 'used' => '2']]);

        $result = $this->storage($db)->merge([], 3, self::DATE, self::DATE, null, false);
        self::assertSame([self::DATE => ['total' => 2, 'slots' => ['' => 2]]], $result);
        self::assertCount(5, $query->getPart(Select::WHERE));
        self::assertSame([null, null, 'used'], array_column($query->getPart(Select::COLUMNS), 2));
    }

    public function testReleaseDeletesOnlyTheGivenQuotesHold(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('delete')->with(self::HOLD, ['quote_id = ?' => 27]);

        $this->storage($db)->release(27);
    }

    public function testCronRemovesOneBoundedBatchOfExpiredHolds(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('quoteIdentifier')->with(self::HOLD)->willReturn('`prefix_kramkit_delivery_hold`');
        $db->expects(self::once())->method('query')->with(
            'DELETE FROM `prefix_kramkit_delivery_hold` WHERE expires_at <= ? ORDER BY expires_at, quote_id LIMIT 500',
            [self::NOW]
        );

        (new PurgeHolds($this->storage($db)))->execute();
    }

    private function assertActiveQuery(Select $query): void
    {
        $tables = $query->getPart(Select::FROM);
        self::assertSame(self::HOLD, $tables['h']['tableName']);
        self::assertSame('prefix_sales_order', $tables['o']['tableName']);
        self::assertSame(
            "o.quote_id = h.quote_id AND (o.state IS NULL OR o.state <> 'canceled')",
            $tables['o']['joinCondition']
        );
        self::assertSame(Select::LEFT_JOIN, $tables['o']['joinType']);
        $conditions = $query->getPart(Select::WHERE);
        self::assertSame(['(o.entity_id IS NULL)', 'AND (h.expires_at > 1800000000)'], array_slice($conditions, 0, 2));
    }

    private function select(): Select
    {
        $adapter = $this->createStub(Mysql::class);
        $adapter->method('quoteInto')->willReturnCallback(static function (string $condition, mixed $value): string {
            $quoted = array_map(
                static fn (int|string $item): string => is_int($item) ? (string)$item : "'$item'",
                (array)$value
            );
            return str_replace('?', implode(', ', $quoted), $condition);
        });
        return new Select($adapter, new SelectRenderer([]));
    }

    private function storage(AdapterInterface $db, ?Fleet $fleet = null): Storage
    {
        if ($fleet === null) {
            $fleet = $this->createStub(Fleet::class);
            $fleet->method('members')->willReturn([3]);
        }
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->with('sales')->willReturn($db);
        $resource->method('getTableName')->willReturnMap([
            ['kramkit_delivery_hold', 'sales', self::HOLD],
            ['sales_order', 'sales', 'prefix_sales_order'],
        ]);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(self::NOW);
        return new Storage($resource, $fleet, $clock);
    }
}

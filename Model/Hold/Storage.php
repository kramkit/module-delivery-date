<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Hold;

use KramKit\DeliveryDate\Model\Fleet;
use KramKit\DeliveryDate\Model\Workload;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Storage
{
    private const TABLE = 'kramkit_delivery_hold';
    private const PURGE_LIMIT = 500;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Fleet $fleet,
        private readonly DateTime $clock
    ) {
    }

    /** Update the selection within the existing hold period, or start a new period when expired. */
    public function put(int $quoteId, int $storeId, string $date, string $slot, ?Workload $workload, int $minutes): int
    {
        $db = $this->db();
        $table = $this->table(self::TABLE);
        $now = (int)$this->clock->gmtTimestamp();
        $expires = $now + $minutes * 60;
        $db->beginTransaction();
        try {
            $db->insertOnDuplicate($table, [
                'quote_id' => $quoteId,
                'store_id' => $storeId,
                'delivery_date' => $date,
                'delivery_slot' => $slot,
                'mass' => $workload?->demand->mass,
                'minutes' => $workload?->demand->minutes,
                'expires_at' => $expires,
            ], [
                'store_id', 'delivery_date', 'delivery_slot', 'mass', 'minutes',
                'expires_at' => new \Zend_Db_Expr(
                    "IF(expires_at > $now, LEAST(expires_at, $expires), $expires)"
                ),
            ]);
            $expiry = $db->fetchOne($db->select()->from($table, ['expires_at'])->where('quote_id = ?', $quoteId));
            if ($expiry === false) {
                throw new \RuntimeException('The delivery hold expiry could not be read.');
            }
            $db->commit();
            return (int)$expiry;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function expiry(int $quoteId, int $storeId, string $date, string $slot, ?Workload $workload): ?int
    {
        $db = $this->db();
        $query = $this->active($db, ['expires_at'])->where('h.quote_id = ?', $quoteId)
            ->where('h.store_id = ?', $storeId)
            ->where('h.delivery_date = ?', $date)
            ->where('h.delivery_slot = ?', $slot);
        if ($workload === null) {
            $query->where('h.mass IS NULL')->where('h.minutes IS NULL');
        } else {
            $query->where('h.mass = ?', $workload->demand->mass)->where('h.minutes = ?', $workload->demand->minutes);
        }
        $expiry = $db->fetchOne($query);
        return $expiry === false ? null : (int)$expiry;
    }

    public function release(int $quoteId): void
    {
        $this->db()->delete($this->table(self::TABLE), ['quote_id = ?' => $quoteId]);
    }

    public function merge(
        array $counts,
        int $storeId,
        string $from,
        string $through,
        ?int $excludeQuoteId,
        bool $includeLoad
    ): array {
        $db = $this->db();
        $query = $this->active($db, ['delivery_date', 'delivery_slot', 'used' => new \Zend_Db_Expr('COUNT(*)')])
            ->where('h.store_id IN (?)', $this->fleet->members($storeId))
            ->where('h.delivery_date >= ?', $from)->where('h.delivery_date <= ?', $through)
            ->group(['h.delivery_date', 'h.delivery_slot']);
        if ($excludeQuoteId !== null) {
            $query->where('h.quote_id <> ?', $excludeQuoteId);
        }
        if ($includeLoad) {
            $query->columns([
                'mass' => new \Zend_Db_Expr('SUM(h.mass)'),
                'minutes' => new \Zend_Db_Expr('SUM(h.minutes)'),
                'missing' => new \Zend_Db_Expr('SUM(CASE WHEN h.mass IS NULL OR h.minutes IS NULL THEN 1 ELSE 0 END)'),
            ], 'h');
        }

        foreach ($db->fetchAll($query) as $row) {
            $date = $row['delivery_date'];
            $slot = $row['delivery_slot'];
            $used = (int)$row['used'];
            $counts[$date] ??= ['total' => 0, 'slots' => []];
            $counts[$date]['total'] += $used;
            $counts[$date]['slots'][$slot] = ($counts[$date]['slots'][$slot] ?? 0) + $used;
            if ($includeLoad) {
                $load = [(int)$row['mass'], (int)$row['minutes'], (int)$row['missing']];
                $counts[$date]['load'] ??= [];
                $counts[$date]['window_load'][$slot] ??= [];
                Workload::add($counts[$date]['load'], ...$load);
                Workload::add($counts[$date]['window_load'][$slot], ...$load);
            }
        }
        return $counts;
    }

    public function purge(): void
    {
        $db = $this->db();
        $table = $db->quoteIdentifier($this->table(self::TABLE));
        $db->query(
            "DELETE FROM $table WHERE expires_at <= ? ORDER BY expires_at, quote_id LIMIT " . self::PURGE_LIMIT,
            [(int)$this->clock->gmtTimestamp()]
        );
    }

    private function active(AdapterInterface $db, array $columns): Select
    {
        // A payment gateway can cancel its order and restore the original cart for another attempt.
        return $db->select()->from(['h' => $this->table(self::TABLE)], $columns)
            ->joinLeft(
                ['o' => $this->table('sales_order')],
                "o.quote_id = h.quote_id AND (o.state IS NULL OR o.state <> 'canceled')",
                []
            )
            ->where('o.entity_id IS NULL')->where('h.expires_at > ?', (int)$this->clock->gmtTimestamp());
    }

    private function db(): AdapterInterface
    {
        return $this->resource->getConnection('sales');
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name, 'sales');
    }
}

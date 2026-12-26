<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use KramKit\DeliveryDate\Model\Hold\Storage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;

class Capacity
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Fleet $fleet,
        private readonly Config $config,
        private readonly Storage $holds
    ) {
    }

    public function withHolds(
        array $counts,
        int $storeId,
        string $from,
        string $through,
        bool $includeLoad,
        ?int $excludeQuoteId = null
    ): array {
        return $this->config->holdMinutes($storeId) > 0
            ? $this->holds->merge($counts, $storeId, $from, $through, $excludeQuoteId, $includeLoad)
            : $counts;
    }

    /** Magento filters order writes against its own cached table description. */
    public function assertLoadColumns(): void
    {
        $db = $this->resource->getConnection('sales');
        $fields = $db->describeTable($this->resource->getTableName('sales_order', 'sales'));
        if (!isset($fields[Workload::MASS], $fields[Workload::MINUTES])) {
            throw new LocalizedException(__('Delivery capacity is being updated. Please try again later.'));
        }
    }

    /**
     * A committed order consumes one stop until canceled. Never count draft quotes or the async grid.
     *
     * @return array<string, array{total:int, slots:array<string, int>, load?:array, window_load?:array}>
     */
    public function counts(
        int $storeId,
        string $from,
        string $through,
        ?int $exclude = null,
        bool $includeLoad = false
    ): array {
        $db = $this->resource->getConnection('sales');
        $query = $db->select()->from(
            $this->resource->getTableName('sales_order', 'sales'),
            ['kramkit_delivery_date', 'kramkit_delivery_slot', 'used' => new \Zend_Db_Expr('COUNT(*)')]
        )->where('store_id IN (?)', $this->fleet->members($storeId))
            ->where('kramkit_delivery_date >= ?', $from)
            ->where('kramkit_delivery_date <= ?', $through)
            ->where('state IS NULL OR state <> ?', Order::STATE_CANCELED)
            ->group(['kramkit_delivery_date', 'kramkit_delivery_slot']);

        if ($includeLoad) {
            $this->assertLoadColumns();
            $query->columns([
                'mass' => new \Zend_Db_Expr('SUM(kramkit_delivery_mass)'),
                'minutes' => new \Zend_Db_Expr('SUM(kramkit_delivery_minutes)'),
                'missing' => new \Zend_Db_Expr(
                    'SUM(CASE WHEN kramkit_delivery_mass IS NULL OR kramkit_delivery_minutes IS NULL THEN 1 ELSE 0 END)'
                ),
            ]);
        }
        if ($exclude !== null) {
            $query->where('entity_id <> ?', $exclude);
        }
        $counts = [];
        foreach ($db->fetchAll($query) as $row) {
            $date = $row['kramkit_delivery_date'];
            $slot = (string)$row['kramkit_delivery_slot'];
            $number = (int)$row['used'];
            $counts[$date] ??= ['total' => 0, 'slots' => []];
            $counts[$date]['total'] += $number;
            // Older bookings can represent date-only delivery as either NULL or an empty string.
            $counts[$date]['slots'][$slot] = ($counts[$date]['slots'][$slot] ?? 0) + $number;
            if ($includeLoad) {
                $load = [
                    'mass' => (int)$row['mass'], 'minutes' => (int)$row['minutes'], 'missing' => (int)$row['missing'],
                ];
                $counts[$date]['load'] ??= [];
                Workload::add($counts[$date]['load'], ...$load);
                $counts[$date]['window_load'][$slot] ??= [];
                Workload::add($counts[$date]['window_load'][$slot], ...$load);
            }
        }
        return $counts;
    }
}

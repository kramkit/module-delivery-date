<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Reminder;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

abstract class Records
{
    protected const TABLE = 'kramkit_delivery_reminder';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DateTime $clock
    ) {
    }

    public function shipped(int $orderId): bool
    {
        $db = $this->db();
        return (bool)$db->fetchOne($db->select()->from($this->table('sales_shipment'), 'entity_id')
            ->where('order_id = ?', $orderId)->limit(1));
    }

    protected function db(): AdapterInterface
    {
        return $this->resource->getConnection('sales');
    }

    protected function table(string $name = self::TABLE): string
    {
        return $this->resource->getTableName($name, 'sales');
    }

    protected function now(): int
    {
        return (int)$this->clock->gmtTimestamp();
    }

    protected function utc(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', $this->now() + $offset);
    }
}

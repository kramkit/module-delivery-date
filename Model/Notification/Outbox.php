<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Notification;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Outbox
{
    private const TABLE = 'kramkit_delivery_change';
    private const BATCH_SIZE = 20;
    private const MAX_ATTEMPTS = 4;
    private const FIRST_RETRY_SECONDS = 300;
    private const CLAIM_SECONDS = 1800;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DateTime $clock
    ) {
    }

    public function due(): array
    {
        $db = $this->connection();
        return $db->fetchAll($db->select()->from($this->table(self::TABLE), [
            'change_id', 'order_id', 'revision', 'new_date', 'new_slot', 'timezone', 'attempts',
        ])->where('notice = ?', 'pending')->where('(next_attempt IS NULL OR next_attempt <= ?)', $this->now())
            ->order('change_id ASC')->limit(self::BATCH_SIZE));
    }

    public function expireClaims(): void
    {
        $this->connection()->update($this->table(self::TABLE), ['notice' => 'uncertain', 'next_attempt' => null], [
            'notice = ?' => 'sending',
            '(next_attempt IS NULL OR next_attempt <= ?)' => $this->now(),
        ]);
    }

    public function claim(int $changeId, int $previousAttempts): bool
    {
        return $this->connection()->update($this->table(self::TABLE), [
            'notice' => 'sending',
            'attempts' => $previousAttempts + 1,
            'next_attempt' => $this->now(self::CLAIM_SECONDS),
        ], [
            'change_id = ?' => $changeId,
            'notice = ?' => 'pending',
            'attempts = ?' => $previousAttempts,
            '(next_attempt IS NULL OR next_attempt <= ?)' => $this->now(),
        ]) === 1;
    }

    public function hasClaim(int $changeId, int $attempt): bool
    {
        $db = $this->connection();
        return (int)$db->fetchOne($db->select()->from($this->table(self::TABLE), ['change_id'])
            ->where('change_id = ?', $changeId)->where('notice = ?', 'sending')->where('attempts = ?', $attempt)
            ->where('next_attempt > ?', $this->now())) === $changeId;
    }

    public function finish(int $changeId, int $attempt, string $notice): void
    {
        $this->transition($changeId, $attempt, $notice, null);
    }

    public function retry(int $changeId, int $attempt): void
    {
        if ($attempt >= self::MAX_ATTEMPTS) {
            $this->finish($changeId, $attempt, 'failed');
            return;
        }
        $delay = self::FIRST_RETRY_SECONDS * (2 ** ($attempt - 1));
        $this->transition($changeId, $attempt, 'pending', $this->now($delay));
    }

    public function order(int $orderId): ?array
    {
        return $this->readOrder($orderId, false);
    }

    /**
     * @template T
     * @param callable(?array): T $callback
     * @return T
     */
    public function withOrderLock(int $orderId, callable $callback): mixed
    {
        $db = $this->connection();
        $db->beginTransaction();
        try {
            $result = $callback($this->readOrder($orderId, true));
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        $db->commit();
        return $result;
    }

    private function readOrder(int $orderId, bool $lock): ?array
    {
        $db = $this->connection();
        $order = $db->fetchRow($db->select()->from($this->table('sales_order'), [
            'entity_id', 'store_id', 'state', 'increment_id', 'customer_email', 'shipping_method',
            'kramkit_delivery_revision',
            'kramkit_delivery_date', 'kramkit_delivery_slot', 'kramkit_delivery_timezone',
        ])->where('entity_id = ?', $orderId)->forUpdate($lock));
        return $order ?: null;
    }

    private function transition(int $changeId, int $attempt, string $notice, ?string $nextAttempt): void
    {
        $this->connection()->update($this->table(self::TABLE), ['notice' => $notice, 'next_attempt' => $nextAttempt], [
            'change_id = ?' => $changeId,
            'notice = ?' => 'sending',
            'attempts = ?' => $attempt,
        ]);
    }

    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection('sales');
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name, 'sales');
    }

    private function now(int $delay = 0): string
    {
        return gmdate('Y-m-d H:i:s', $this->clock->gmtTimestamp() + $delay);
    }
}

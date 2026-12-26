<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Reminder;

use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order;

class Queue extends Records
{
    public const BATCH = 20;

    /** An indexed order lookup also covers bookings made before reminders were enabled. */
    private function candidates(int $store, string $date, string $timezone, array $methods): Select
    {
        $db = $this->db();
        $query = $db->select()->from(['o' => $this->table('sales_order')], [
            'order_id' => 'entity_id', 'store_id', 'revision' => 'kramkit_delivery_revision',
            'delivery_date' => 'kramkit_delivery_date', 'delivery_slot' => 'kramkit_delivery_slot',
            'timezone' => 'kramkit_delivery_timezone',
        ])->joinLeft(['r' => $this->table()],
            'r.order_id = o.entity_id AND r.revision = o.kramkit_delivery_revision', [])
            ->joinLeft(['s' => $this->table('sales_shipment')], 's.order_id = o.entity_id', [])
            ->where('o.store_id = ?', $store)->where('o.kramkit_delivery_date = ?', $date)
            ->where('o.kramkit_delivery_timezone = ?', $timezone)
            ->where('o.state IN (?)', [Order::STATE_NEW, Order::STATE_PROCESSING])
            ->where('o.customer_email <> ?', '')->where('o.shipping_method <> ?', '')
            ->where('r.reminder_id IS NULL')->where('s.entity_id IS NULL');
        if ($methods) {
            $query->where('o.shipping_method IN (?)', $methods);
        }
        return $query;
    }

    public function fresh(int $store, string $date, string $timezone, array $methods, array $windows): array
    {
        if (!$windows) {
            return [];
        }
        return $this->db()->fetchAll($this->candidates($store, $date, $timezone, $methods)
            ->where("COALESCE(o.kramkit_delivery_slot, '') IN (?)", $windows)
            ->order('o.entity_id ASC')->limit(self::BATCH));
    }

    public function preview(int $store, string $date, string $timezone, array $methods, array $windows): array
    {
        $query = $this->candidates($store, $date, $timezone, $methods)->reset(Select::COLUMNS)
            ->columns(['o.kramkit_delivery_slot', 'total' => new \Zend_Db_Expr('COUNT(*)')])
            ->group('o.kramkit_delivery_slot');
        $totals = ['ready' => 0, 'held' => 0];
        foreach ($this->db()->fetchAll($query) as $row) {
            $key = in_array((string)$row['kramkit_delivery_slot'], $windows, true) ? 'ready' : 'held';
            $totals[$key] += (int)$row['total'];
        }
        return $totals;
    }

    public function retries(): array
    {
        return $this->db()->fetchAll($this->db()->select()->from($this->table())
            ->where('notice = ?', 'pending')->where('next_attempt <= ?', $this->utc())
            ->order(['next_attempt ASC', 'reminder_id ASC'])->limit(self::BATCH));
    }

    public function clean(): void
    {
        $db = $this->db();
        $db->update($this->table(), ['notice' => 'uncertain', 'next_attempt' => null],
            ['notice = ?' => 'sending', 'next_attempt <= ?' => $this->utc()]);
        $db->update($this->table(), ['code_hash' => null, 'recipient_tag' => null, 'expires_at' => null],
            ['expires_at <= ?' => $this->utc()]);
    }

    /** Commit the claim before preparing mail. A lost worker must not trigger a second handoff. */
    public function claim(array $candidate): ?array
    {
        $db = $this->db();
        $attempts = (int)($candidate['attempts'] ?? 0);
        $claim = ['notice' => 'sending', 'attempts' => $attempts + 1, 'next_attempt' => $this->utc(1800)];
        if (isset($candidate['reminder_id'])) {
            $changed = $db->update($this->table(), $claim, [
                'reminder_id = ?' => (int)$candidate['reminder_id'], 'notice = ?' => 'pending',
                'attempts = ?' => $attempts, 'next_attempt <= ?' => $this->utc(),
            ]);
            return $changed === 1 ? $claim + $candidate : null;
        }
        $db->insert($this->table(), $claim + $candidate);
        return ['reminder_id' => (int)$db->lastInsertId($this->table())] + $claim + $candidate;
    }

    public function owns(array $claim): bool
    {
        $db = $this->db();
        return (bool)$db->fetchOne($db->select()->from($this->table(), 'reminder_id')
            ->where('reminder_id = ?', (int)$claim['reminder_id'])->where('attempts = ?', (int)$claim['attempts'])
            ->where('notice = ?', 'sending')->where('next_attempt > ?', $this->utc())->forUpdate(true));
    }

    public function sent(array $claim, #[\SensitiveParameter] string $value, string $email, int $deadline): void
    {
        $this->finish($claim, 'sent', [
            'sent_at' => $this->utc(), 'code_hash' => Code::digest($value),
            'recipient_tag' => Code::recipient($value, $email), 'expires_at' => gmdate('Y-m-d H:i:s', $deadline),
        ]);
    }

    public function retry(array $claim): void
    {
        $attempt = (int)$claim['attempts'];
        if ($attempt >= 4) {
            $this->finish($claim, 'failed');
            return;
        }
        $this->finish($claim, 'pending', ['next_attempt' => $this->utc(300 * 2 ** ($attempt - 1))]);
    }

    public function finish(array $claim, string $state, array $fields = []): void
    {
        $this->db()->update($this->table(), $fields + ['notice' => $state, 'next_attempt' => null], [
            'reminder_id = ?' => (int)$claim['reminder_id'], 'attempts = ?' => (int)$claim['attempts'],
            'notice = ?' => 'sending',
        ]);
    }
}

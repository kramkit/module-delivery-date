<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Reminder;

use KramKit\DeliveryDate\Model\Fleet;
use KramKit\DeliveryDate\Model\Notification\Outbox;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Model\Order;

class Access extends Records
{
    public function __construct(
        ResourceConnection $resource,
        DateTime $clock,
        private readonly Outbox $orders,
        private readonly Policy $policy,
        private readonly Fleet $fleet
    ) {
        parent::__construct($resource, $clock);
    }

    /** A code can record one response. It never grants access to order details or delivery changes. */
    public function reply(int $storeId, #[\SensitiveParameter] string $code, string $choice): void
    {
        $value = Code::normalize($code);
        if (!$value || $storeId < 1 || !in_array($choice, ['confirmed', 'help'], true)) {
            $this->reject();
        }
        $digest = Code::digest($value);
        $db = $this->db();
        $id = (int)$db->fetchOne($db->select()->from($this->table(), 'order_id')
            ->where('code_hash = ?', $digest)->where('store_id = ?', $storeId));
        if (!$id) {
            $this->reject();
        }

        // Keep the lock order identical to the sender. A concurrent move invalidates this revision.
        $this->orders->withOrderLock($id, function (?array $order) use ($db, $id, $storeId, $digest, $value, $choice): void {
            $row = $db->fetchRow($db->select()->from($this->table())
                ->where('order_id = ?', $id)->where('store_id = ?', $storeId)
                ->where('code_hash = ?', $digest)->where('notice = ?', 'sent')
                ->where('reply IS NULL')->where('expires_at > ?', $this->utc())->forUpdate(true));
            if (!$row || !$this->policy->eligible($row, $order, $this->now()) || $this->shipped($id)
                || !hash_equals((string)$row['recipient_tag'], Code::recipient($value, (string)$order['customer_email']))
            ) {
                $this->reject();
            }
            $changed = $db->update($this->table(), [
                'reply' => $choice, 'replied_at' => $this->utc(), 'code_hash' => null,
                'recipient_tag' => null, 'expires_at' => null,
            ], ['reminder_id = ?' => (int)$row['reminder_id'], 'code_hash = ?' => $digest, 'reply IS NULL']);
            if ($changed !== 1) {
                $this->reject();
            }
        });
    }

    /** Resolve only a current request on the viewed day of the selected fleet. */
    public function resolve(int $storeId, string $date, int $reminderId, int $adminId): void
    {
        $error = __('This contact request is no longer open on the selected day. Reload the delivery schedule.');
        if (min($storeId, $reminderId, $adminId) < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            throw new LocalizedException($error);
        }
        $db = $this->db();
        $id = (int)$db->fetchOne($db->select()->from($this->table(), 'order_id')
            ->where('reminder_id = ?', $reminderId));
        if (!$id) {
            throw new LocalizedException($error);
        }
        $members = $this->fleet->members($storeId);
        $this->orders->withOrderLock($id, function (?array $order) use (
            $db, $date, $reminderId, $adminId, $members, $error
        ): void {
            $row = $db->fetchRow($db->select()->from($this->table())
                ->where('reminder_id = ?', $reminderId)->where('reply = ?', 'help')->forUpdate(true));
            if (!$row || !$this->policy->matches($row, $order) || $row['delivery_date'] !== $date
                || !in_array((int)$row['store_id'], $members, true) || $order['state'] === Order::STATE_CANCELED
            ) {
                throw new LocalizedException($error);
            }
            $changed = $db->update($this->table(), [
                'reply' => 'resolved', 'resolved_at' => $this->utc(), 'resolved_by' => $adminId,
            ], ['reminder_id = ?' => $reminderId, 'reply = ?' => 'help']);
            if ($changed !== 1) {
                throw new LocalizedException($error);
            }
        });
    }

    private function reject(): never
    {
        throw new LocalizedException(__('The delivery reply could not be accepted.'));
    }
}

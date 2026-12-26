<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\LocalDay;
use KramKit\DeliveryDate\Model\Recovery\Request as RecoveryRequest;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

class Reschedule
{
    public function __construct(
        private readonly Config $config,
        private readonly Availability $availability,
        private readonly DayLock $lock,
        private readonly ResourceConnection $resource,
        private readonly OrderFactory $orders,
        private readonly OrderResource $orderResource
    ) {
    }

    public function allowed(Order $order, string $actor, int $actorId): bool
    {
        $store = (int)$order->getStoreId();
        $date = (string)$order->getData('kramkit_delivery_date');
        if (!$date || !$store || $actorId < 1 || !in_array($actor, ['customer', 'admin'], true)
            || !in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PROCESSING], true)
            || !$this->config->eligible($store, (string)$order->getShippingMethod())
            || $order->getData('kramkit_delivery_timezone') !== $this->config->timezone($store)->getName()
        ) {
            return false;
        }
        if ($actor === 'customer' && ($order->getCustomerIsGuest() || (int)$order->getCustomerId() !== $actorId
            || $this->config->operation($store, 'customer_changes') !== '1')
        ) {
            return false;
        }
        $slot = (string)$order->getData('kramkit_delivery_slot');
        $start = $slot === '' ? 0 : (int)substr($slot, 0, 2) * 60 + (int)substr($slot, 3, 2);
        $day = new LocalDay(new DateTimeImmutable($date, new DateTimeZone('UTC')), $this->config->timezone($store));
        $instant = $day->instant($start, true);
        $deadline = $actor === 'customer' ? (int)$this->config->operation($store, 'deadline') : 0;
        if (!$instant || time() >= $instant - $deadline * 3600) {
            return false;
        }
        $db = $this->resource->getConnection('sales');
        return !$db->fetchOne($db->select()->from($this->table('sales_shipment'), 'entity_id')
            ->where('order_id = ?', (int)$order->getId())->limit(1));
    }

    public function options(Order $order, string $actor, int $actorId): array
    {
        if (!$this->allowed($order, $actor, $actorId)) {
            return [];
        }
        return $this->availability->days(
            (int)$order->getStoreId(), $this->config->forOrder($order), null, (int)$order->getId(),
            $this->config->workload((int)$order->getStoreId())?->forOrder($order)
        );
    }

    /** The caller supplies the authenticated actor. Recheck ownership and the deadline under a row lock. */
    public function move(
        int $orderId,
        int $revision,
        string $actor,
        int $actorId,
        string $date,
        string $slot,
        string $reason,
        ?int $expectedStoreId = null
    ): void {
        $choice = $this->choice($date, $slot, $reason);
        $order = $this->load($orderId);
        $store = (int)$order->getStoreId();
        if (($expectedStoreId !== null && $store !== $expectedStoreId) || !$this->allowed($order, $actor, $actorId)) {
            throw new LocalizedException(__('This delivery cannot be changed.'));
        }
        $this->commitMoves($store, $actor, $actorId, [
            $orderId => ['store_id' => $store, 'revision' => $revision, 'choice' => $choice],
        ]);
    }

    /** The caller must consume a complete, server-side preview from the current Admin session. */
    public function applyPlan(array $plan, int $adminId, string $reason): void
    {
        if ($adminId < 1 || $plan['admin'] !== $adminId || $plan['expires'] <= time()
            || !$plan['moves'] || count($plan['moves']) > RecoveryRequest::MAX_ORDERS
            || $this->config->owner($plan['store']) !== $plan['owner']
        ) {
            throw new LocalizedException(__('Preview the delivery changes again.'));
        }
        $moves = [];
        foreach ($plan['moves'] as $id => $row) {
            if ($row['date'] <= $plan['date'] || $this->config->owner($row['store_id']) !== $plan['owner']) {
                throw new LocalizedException(__('The delivery schedule changed. Preview the changes again.'));
            }
            $moves[$id] = [
                'store_id' => $row['store_id'], 'revision' => $row['revision'],
                'choice' => $this->choice($row['date'], $row['new_slot'], $reason),
                'original' => [$plan['date'], $row['slot'], $plan['timezone'], $row['notify']],
            ];
        }
        $this->commitMoves($plan['store'], 'admin', $adminId, $moves);
    }

    private function choice(string $date, string $slot, string $reason): Selection
    {
        $choice = Selection::fromInput($date, $slot, $reason, true, true);
        if ($choice->note === '' || !preg_match('/\S/u', $choice->note)) {
            throw new LocalizedException(__('Enter a reason for changing the delivery.'));
        }
        return $choice;
    }

    /** Take every row lock before the first consistent read. Later checks see earlier writes in this transaction. */
    private function commitMoves(int $store, string $actor, int $actorId, array $moves): void
    {
        ksort($moves, SORT_NUMERIC);
        $dates = array_map(static fn (array $move): string => $move['choice']->date, $moves);
        $this->lock->executeMany($store, $dates, function () use ($moves, $actor, $actorId): void {
            $db = $this->resource->getConnection('sales');
            $db->beginTransaction();
            try {
                $db->fetchCol($db->select()->from($this->table('sales_order'), 'entity_id')
                    ->where('entity_id IN (?)', array_keys($moves))->order('entity_id ASC')->forUpdate(true));
                foreach ($moves as $id => $move) {
                    $this->write($this->load($id), $actor, $actorId, $move);
                }
                $db->commit();
            } catch (\Throwable $error) {
                $db->rollBack();
                throw $error;
            }
        });
    }

    private function write(Order $order, string $actor, int $actorId, array $move): void
    {
        $orderId = (int)$order->getId();
        $store = (int)$order->getStoreId();
        if ($store !== $move['store_id'] || !$this->allowed($order, $actor, $actorId)) {
            throw new LocalizedException(__('This delivery cannot be changed.'));
        }
        $revision = $move['revision'];
        $oldDate = (string)$order->getData('kramkit_delivery_date');
        $oldSlot = (string)$order->getData('kramkit_delivery_slot');
        $timezone = $order->getData('kramkit_delivery_timezone');
        $notify = $this->config->operation($store, 'notify') === '1';
        if ((int)$order->getData('kramkit_delivery_revision') !== $revision
            || (isset($move['original']) && $move['original'] !== [$oldDate, $oldSlot, $timezone, $notify])
        ) {
            throw new AppointmentRevisionConflict(__('The order changed. Reload the order and review its delivery.'));
        }
        $choice = $move['choice'];
        if ($oldDate === $choice->date && $oldSlot === $choice->slot) {
            throw new LocalizedException(__('Choose a different date or time.'));
        }
        $load = $this->config->workload($store)?->forOrder($order);
        $this->availability->assertAvailable(
            $store, $this->config->forOrder($order), $choice->date, $choice->slot, $orderId, $load
        );
        $change = [
            'kramkit_delivery_date' => $choice->date,
            'kramkit_delivery_slot' => $choice->slot ?: null,
        ];
        $db = $this->resource->getConnection('sales');
        $where = ['entity_id = ?' => $orderId];
        $db->update($this->table('sales_order'), $change + ($load?->snapshot() ?? [])
            + ['kramkit_delivery_revision' => $revision + 1], $where);
        $db->update($this->table('sales_order_grid'), $change, $where);
        $db->insert($this->table('kramkit_delivery_change'), [
            'order_id' => $orderId, 'revision' => $revision + 1, 'actor' => $actor, 'actor_id' => $actorId,
            'old_date' => $oldDate, 'old_slot' => $oldSlot ?: null, 'new_date' => $choice->date,
            'new_slot' => $choice->slot ?: null, 'timezone' => $timezone,
            'reason' => $choice->note, 'notice' => $notify ? 'pending' : 'off',
        ]);
    }

    public function history(int $orderId): array
    {
        $db = $this->resource->getConnection('sales');
        return $db->fetchAll($db->select()->from($this->table('kramkit_delivery_change'))
            ->where('order_id = ?', $orderId)->order('revision DESC')->limit(50));
    }

    private function load(int $id): Order
    {
        $order = $this->orders->create();
        $this->orderResource->load($order, $id);
        if (!$order->getId()) {
            throw new LocalizedException(__('This delivery cannot be changed.'));
        }
        return $order;
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name, 'sales');
    }
}

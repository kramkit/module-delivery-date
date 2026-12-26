<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/** Fill missing capacity snapshots without moving bookings or overwriting an earlier measurement. */
class MeasureBookings
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Fleet $fleet,
        private readonly Config $config,
        private readonly DayLock $lock,
        private readonly OrderFactory $orders,
        private readonly OrderResource $orderResource
    ) {
    }

    public function run(int $storeId, string $from, string $through, bool $apply): iterable
    {
        if (!$this->config->workload($storeId)) {
            throw new LocalizedException(__('Configure vehicle and service limits on the calendar owner first.'));
        }
        $db = $this->resource->getConnection('sales');
        $table = $this->resource->getTableName('sales_order', 'sales');
        $members = $this->fleet->members($storeId);
        $cursor = 0;
        do {
            $rows = $db->fetchAll($db->select()->from($table, ['entity_id', 'store_id', 'kramkit_delivery_date'])
                ->where('store_id IN (?)', $members)
                ->where('entity_id > ?', $cursor)
                ->where('kramkit_delivery_date >= ?', $from)
                ->where('kramkit_delivery_date <= ?', $through)
                ->where('state IS NULL OR state <> ?', Order::STATE_CANCELED)
                ->where('kramkit_delivery_mass IS NULL OR kramkit_delivery_minutes IS NULL')
                ->order('entity_id')->limit(100));
            foreach ($rows as $row) {
                $cursor = (int)$row['entity_id'];
                $date = $row['kramkit_delivery_date'];
                $member = (int)$row['store_id'];
                $check = fn () => $this->measure($cursor, $member, $date, $apply);
                try {
                    $result = $apply ? $this->lock->execute($member, $date, $check) : $check();
                } catch (LocalizedException) {
                    $result = ['status' => 'review'];
                }
                yield ['id' => $cursor, 'date' => $date] + $result;
            }
        } while (count($rows) === 100);
    }

    private function measure(int $id, int $member, string $date, bool $apply): array
    {
        $order = $this->orders->create();
        $this->orderResource->load($order, $id);
        if ((int)$order->getStoreId() !== $member || $order->getData('kramkit_delivery_date') !== $date
            || $order->getState() === Order::STATE_CANCELED
            || ($order->getData(Workload::MASS) !== null && $order->getData(Workload::MINUTES) !== null)
        ) {
            return ['status' => 'changed'];
        }
        $load = $this->config->workload($member)?->forOrder($order, false);
        if (!$load || !$order->getAllItems()) {
            return ['status' => 'review'];
        }
        $result = [
            'mass' => $load->policy->formatMass($load->demand->mass) . ' ' . $load->policy->weightUnit(),
            'minutes' => $load->demand->minutes,
        ];
        if (!$apply) {
            return ['status' => 'preview'] + $result;
        }
        $db = $this->resource->getConnection('sales');
        $saved = $db->update($this->resource->getTableName('sales_order', 'sales'), $load->snapshot(), [
            'entity_id = ?' => $id,
            'store_id = ?' => $member,
            'kramkit_delivery_date = ?' => $date,
            'kramkit_delivery_revision = ?' => (int)$order->getData('kramkit_delivery_revision'),
            '(state IS NULL OR state <> ?)' => Order::STATE_CANCELED,
            '(kramkit_delivery_mass IS NULL OR kramkit_delivery_minutes IS NULL)',
        ]);
        return ['status' => $saved ? 'saved' : 'changed'] + $result;
    }
}

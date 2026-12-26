<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Recovery;

use DateTimeImmutable;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Fleet;
use KramKit\DeliveryDate\Model\Reschedule;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\StoreManagerInterface;

class Planner
{
    public function __construct(
        private readonly Config $config,
        private readonly Fleet $fleet,
        private readonly Capacity $capacity,
        private readonly Reschedule $reschedule,
        private readonly OrderFactory $orders,
        private readonly OrderResource $orderResource,
        private readonly StoreManagerInterface $stores,
        private readonly Allocator $allocator
    ) {
    }

    /** Read current bookings without holding capacity while the dispatcher reviews the proposal. */
    public function preview(Request $request, int $adminId): array
    {
        $store = $request->store;
        $views = $this->stores->getStores();
        if (!isset($views[$store]) || $adminId < 1) {
            throw new LocalizedException(__('Reload the delivery schedule.'));
        }
        $now = new DateTimeImmutable('now', $this->config->timezone($store));
        $request->validateRange($now);
        $members = $this->fleet->members($store);
        $owner = $this->config->owner($store);
        $requests = $rows = [];
        foreach ($request->orders as $id) {
            $order = $this->orders->create();
            $this->orderResource->load($order, $id);
            $view = (int)$order->getStoreId();
            if (!$order->getId() || !isset($views[$view]) || !in_array($view, $members, true)
                || $this->config->owner($view) !== $owner
                || $order->getData('kramkit_delivery_date') !== $request->date
            ) {
                throw new LocalizedException(__('The selected orders no longer match this schedule. Reload the day.'));
            }
            $slot = (string)$order->getData('kramkit_delivery_slot');
            if ($this->reschedule->allowed($order, 'admin', $adminId)) {
                try {
                    $requests[$id] = [
                        'schedule' => $this->config->forOrder($order),
                        'workload' => $this->config->workload($view)?->forOrder($order),
                        'slot' => $slot,
                    ];
                } catch (LocalizedException) {
                    // A missing measurement or invalid service configuration blocks the entire plan.
                }
            }
            $rows[$id] = [
                'id' => $id, 'number' => (string)$order->getIncrementId(),
                'store_id' => $view, 'store' => $views[$view]->getName() . ' (' . $views[$view]->getCode() . ')',
                'revision' => (int)$order->getData('kramkit_delivery_revision'), 'slot' => $slot,
                'notify' => $this->config->operation($view, 'notify') === '1',
            ];
        }
        $includeLoad = $this->config->workload($store) !== null;
        $counts = $this->capacity->counts($store, $request->from, $request->through, null, $includeLoad);
        $counts = $this->capacity->withHolds($counts, $store, $request->from, $request->through, $includeLoad);
        $proposal = $this->allocator->allocate(
            $requests, $counts, $now, $request->from, $request->through, $request->preferSame
        );
        foreach ($rows as $id => $row) {
            $choice = $proposal['assignments'][$id] ?? null;
            $rows[$id] += [
                'date' => $choice['date'] ?? null, 'new_slot' => $choice['slot'] ?? '',
                'issue' => $choice ? '' : ($proposal['issues'][$id] ?? 'ineligible'),
            ];
        }
        return [
            'store' => $store, 'owner' => $owner, 'date' => $request->date, 'from' => $request->from,
            'through' => $request->through, 'prefer_same' => $request->preferSame,
            'latest' => Request::lastDay($now),
            'timezone' => $now->getTimezone()->getName(), 'rows' => array_values($rows),
        ];
    }
}

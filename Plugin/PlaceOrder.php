<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Plugin;

use KramKit\DeliveryDate\Model\Availability;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\DayLock;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;

class PlaceOrder
{
    public function __construct(
        private readonly Config $config,
        private readonly Availability $availability,
        private readonly DayLock $dayLock
    ) {
    }

    public function aroundPlace(
        OrderManagementInterface $subject,
        callable $proceed,
        OrderInterface $order
    ): OrderInterface {
        if (!$order instanceof Order || !$order->getData('kramkit_delivery_date')) {
            return $proceed($order);
        }
        $date = (string)$order->getData('kramkit_delivery_date');
        $slot = (string)$order->getData('kramkit_delivery_slot');
        $storeId = (int)$order->getStoreId();
        $schedule = $this->config->forOrder($order);
        $load = $this->config->workload($storeId)?->forOrder($order, false);
        $place = function () use ($storeId, $schedule, $date, $slot, $proceed, $order, $load): OrderInterface {
            $this->availability->assertAvailable(
                $storeId, $schedule, $date, $slot, workload: $load, excludeQuoteId: (int)$order->getQuoteId() ?: null
            );
            if ($load) {
                $order->addData($load->snapshot());
            }
            return $proceed($order);
        };
        return ($load || $this->availability->limited($schedule)) ? $this->dayLock->execute($storeId, $date, $place) : $place();
    }
}

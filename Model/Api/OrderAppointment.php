<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Model\AppointmentRevisionConflict;
use KramKit\DeliveryDate\Model\Reschedule;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

class OrderAppointment
{
    public function __construct(
        private readonly OrderFactory $orders,
        private readonly OrderResource $resource,
        private readonly Reschedule $reschedule
    ) {
    }

    public function get(string $orderId, int $customerId, int $storeId): Appointment
    {
        return $this->appointment($this->load($orderId, $customerId, $storeId), $customerId);
    }

    public function options(string $orderId, int $customerId, int $storeId): AppointmentOptions
    {
        $order = $this->load($orderId, $customerId, $storeId);
        $currentDate = (string)$order->getData('kramkit_delivery_date');
        $currentSlot = (string)$order->getData('kramkit_delivery_slot');
        $options = [];
        foreach ($this->reschedule->options($order, 'customer', $customerId) as $day) {
            $slots = [];
            foreach ($day['slots'] as ['id' => $slot]) {
                if ($day['date'] !== $currentDate || $slot !== $currentSlot) {
                    $slots[] = $slot;
                }
            }
            if ($slots !== []) {
                $options[] = new AppointmentDay($day['date'], $slots);
            }
        }

        return new AppointmentOptions(
            (int)$order->getData('kramkit_delivery_revision'),
            (string)$order->getData('kramkit_delivery_timezone'),
            $options
        );
    }

    public function reschedule(
        string $orderId,
        int $customerId,
        int $storeId,
        int $revision,
        string $date,
        string $slot,
        string $reason
    ): Appointment {
        $order = $this->load($orderId, $customerId, $storeId);
        if (!$this->reschedule->allowed($order, 'customer', $customerId)) {
            throw new InputException(__('This delivery cannot be changed.'));
        }
        if ((int)$order->getData('kramkit_delivery_revision') !== $revision) {
            throw new AppointmentRevisionConflict(__('The order changed. Reload the order and review its delivery.'));
        }

        try {
            $this->reschedule->move((int)$order->getId(), $revision, 'customer', $customerId, $date, $slot, $reason, $storeId);
        } catch (AppointmentRevisionConflict $e) {
            throw $e;
        } catch (LocalizedException $e) {
            throw new InputException(__($e->getRawMessage(), $e->getParameters()), $e);
        }
        return $this->get($orderId, $customerId, $storeId);
    }

    private function load(string $orderId, int $customerId, int $storeId): Order
    {
        $id = filter_var($orderId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
        if ($customerId < 1 || $storeId < 1 || !ctype_digit($orderId) || $id === false) {
            throw new NoSuchEntityException(__('The delivery appointment is unavailable in this store.'));
        }

        // Load a fresh snapshot because the move updates the order outside the repository registry.
        $order = $this->orders->create();
        $this->resource->load($order, $id);
        if ((int)$order->getId() !== $id || (int)$order->getStoreId() !== $storeId
            || (int)$order->getCustomerId() !== $customerId || $order->getCustomerIsGuest()
            || !$order->getData('kramkit_delivery_date')
        ) {
            throw new NoSuchEntityException(__('The delivery appointment is unavailable in this store.'));
        }
        return $order;
    }

    private function appointment(Order $order, int $customerId): Appointment
    {
        return new Appointment(
            (string)$order->getData('kramkit_delivery_date'),
            (string)$order->getData('kramkit_delivery_slot'),
            (string)$order->getData('kramkit_delivery_timezone'),
            (int)$order->getData('kramkit_delivery_revision'),
            $this->reschedule->allowed($order, 'customer', $customerId)
        );
    }
}

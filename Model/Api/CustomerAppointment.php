<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\CustomerAppointmentInterface;
use KramKit\DeliveryDate\Api\Data\AppointmentInterface;
use KramKit\DeliveryDate\Api\Data\AppointmentOptionsInterface;
use KramKit\DeliveryDate\Model\AppointmentRevisionConflict;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Webapi\Exception;
use Magento\Store\Model\StoreManagerInterface;

class CustomerAppointment implements CustomerAppointmentInterface
{
    public function __construct(
        private readonly OrderAppointment $appointments,
        private readonly UserContextInterface $user,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function get(string $orderId): AppointmentInterface
    {
        return $this->appointments->get($orderId, $this->customerId(), (int)$this->stores->getStore()->getId());
    }

    public function options(string $orderId): AppointmentOptionsInterface
    {
        return $this->appointments->options($orderId, $this->customerId(), (int)$this->stores->getStore()->getId());
    }

    public function reschedule(
        string $orderId,
        int $revision,
        string $date,
        string $reason,
        string $slot = ''
    ): AppointmentInterface {
        try {
            return $this->appointments->reschedule(
                $orderId,
                $this->customerId(),
                (int)$this->stores->getStore()->getId(),
                $revision,
                $date,
                $slot,
                $reason
            );
        } catch (AppointmentRevisionConflict $e) {
            throw new Exception(__($e->getRawMessage(), $e->getParameters()), 0, 409);
        }
    }

    private function customerId(): int
    {
        return (int)$this->user->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
            ? (int)$this->user->getUserId()
            : 0;
    }
}

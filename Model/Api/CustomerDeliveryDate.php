<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\CustomerDeliveryDateInterface;
use KramKit\DeliveryDate\Api\Data\DeliveryDateOptionsInterface;
use Magento\Store\Model\StoreManagerInterface;

class CustomerDeliveryDate implements CustomerDeliveryDateInterface
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly CartLookup $lookup,
        private readonly CartDeliveryDate $deliveryDate
    ) {
    }

    public function get(int $customerId): DeliveryDateOptionsInterface
    {
        $cart = $this->lookup->customer($customerId, (int)$this->stores->getStore()->getId());
        return new DeliveryDateOptions($this->deliveryDate->options($cart));
    }

    public function save(int $customerId, string $date, string $slot = '', string $note = ''): bool
    {
        $cart = $this->lookup->customer($customerId, (int)$this->stores->getStore()->getId());
        return $this->deliveryDate->save($cart, $date, $slot, $note);
    }
}

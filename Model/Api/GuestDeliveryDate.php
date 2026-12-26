<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\Data\DeliveryDateOptionsInterface;
use KramKit\DeliveryDate\Api\GuestDeliveryDateInterface;
use Magento\Store\Model\StoreManagerInterface;

class GuestDeliveryDate implements GuestDeliveryDateInterface
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly CartLookup $lookup,
        private readonly CartDeliveryDate $deliveryDate
    ) {
    }

    public function get(string $cartId): DeliveryDateOptionsInterface
    {
        $cart = $this->lookup->masked($cartId, 0, (int)$this->stores->getStore()->getId());
        return new DeliveryDateOptions($this->deliveryDate->options($cart));
    }

    public function save(string $cartId, string $date, string $slot = '', string $note = ''): bool
    {
        $cart = $this->lookup->masked($cartId, 0, (int)$this->stores->getStore()->getId());
        return $this->deliveryDate->save($cart, $date, $slot, $note);
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api;

use KramKit\DeliveryDate\Api\Data\DeliveryDateOptionsInterface;

/** @api */
interface GuestDeliveryDateInterface
{
    /**
     * Get delivery options for the guest cart identified by its masked ID.
     *
     * @param string $cartId
     * @return \KramKit\DeliveryDate\Api\Data\DeliveryDateOptionsInterface
     */
    public function get(string $cartId): DeliveryDateOptionsInterface;

    /**
     * Save or clear the delivery selection for a masked guest cart.
     *
     * @param string $cartId
     * @param string $date
     * @param string $slot
     * @param string $note
     * @return bool
     */
    public function save(string $cartId, string $date, string $slot = '', string $note = ''): bool;
}

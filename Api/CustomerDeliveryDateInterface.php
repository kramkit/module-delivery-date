<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api;

use KramKit\DeliveryDate\Api\Data\DeliveryDateOptionsInterface;

/** @api */
interface CustomerDeliveryDateInterface
{
    /**
     * Get the customer's delivery options for their current cart and shipping method.
     *
     * @param int $customerId
     * @return \KramKit\DeliveryDate\Api\Data\DeliveryDateOptionsInterface
     */
    public function get(int $customerId): DeliveryDateOptionsInterface;

    /**
     * Save or clear the current cart's delivery selection.
     *
     * @param int $customerId
     * @param string $date
     * @param string $slot
     * @param string $note
     * @return bool
     */
    public function save(int $customerId, string $date, string $slot = '', string $note = ''): bool;
}

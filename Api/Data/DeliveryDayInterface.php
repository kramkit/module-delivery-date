<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api\Data;

/** @api */
interface DeliveryDayInterface
{
    /** @return string */
    public function getDate(): string;

    /** @return string */
    public function getReason(): string;

    /** @return \KramKit\DeliveryDate\Api\Data\DeliverySlotInterface[] */
    public function getSlots(): array;
}

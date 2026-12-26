<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api\Data;

/** @api */
interface AppointmentDayInterface
{
    /** @return string */
    public function getDate(): string;

    /** @return \KramKit\DeliveryDate\Api\Data\DeliverySlotInterface[] */
    public function getSlots(): array;
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api\Data;

/** @api */
interface DeliverySlotInterface
{
    /** @return string */
    public function getId(): string;
}

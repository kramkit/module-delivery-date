<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\Data\DeliverySlotInterface;

final readonly class DeliverySlot implements DeliverySlotInterface
{
    public function __construct(private string $id)
    {
    }

    public function getId(): string
    {
        return $this->id;
    }
}

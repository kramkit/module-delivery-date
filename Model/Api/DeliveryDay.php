<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\Data\DeliveryDayInterface;

final readonly class DeliveryDay implements DeliveryDayInterface
{
    private array $slots;

    public function __construct(private array $day)
    {
        $this->slots = array_map(static fn (array $slot): DeliverySlot => new DeliverySlot($slot['id']), $day['slots']);
    }

    public function getDate(): string
    {
        return $this->day['date'];
    }

    public function getReason(): string
    {
        return $this->day['reason'];
    }

    public function getSlots(): array
    {
        return $this->slots;
    }
}

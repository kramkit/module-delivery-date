<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\Data\AppointmentDayInterface;

final readonly class AppointmentDay implements AppointmentDayInterface
{
    /** @param list<string> $slots */
    public function __construct(private string $date, private array $slots)
    {
    }

    public function getDate(): string
    {
        return $this->date;
    }

    public function getSlots(): array
    {
        return array_map(static fn (string $id): DeliverySlot => new DeliverySlot($id), $this->slots);
    }

    public function toArray(): array
    {
        return [
            'date' => $this->date,
            'slots' => array_map(static fn (string $id): array => ['id' => $id], $this->slots),
        ];
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\Data\AppointmentInterface;

final readonly class Appointment implements AppointmentInterface
{
    public function __construct(
        private string $date,
        private string $slot,
        private string $timezone,
        private int $revision,
        private bool $canReschedule
    ) {
    }

    public function getDate(): string
    {
        return $this->date;
    }

    public function getSlot(): string
    {
        return $this->slot;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getCanReschedule(): bool
    {
        return $this->canReschedule;
    }

    public function toArray(): array
    {
        return [
            'date' => $this->date,
            'slot' => $this->slot,
            'timezone' => $this->timezone,
            'revision' => $this->revision,
            'can_reschedule' => $this->canReschedule,
        ];
    }
}

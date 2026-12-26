<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\Data\AppointmentOptionsInterface;

final readonly class AppointmentOptions implements AppointmentOptionsInterface
{
    /** @param list<AppointmentDay> $days */
    public function __construct(
        private int $revision,
        private string $timezone,
        private array $days
    ) {
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function getDays(): array
    {
        return $this->days;
    }

    public function toArray(): array
    {
        return [
            'revision' => $this->revision,
            'timezone' => $this->timezone,
            'days' => array_map(static fn (AppointmentDay $day): array => $day->toArray(), $this->days),
        ];
    }
}

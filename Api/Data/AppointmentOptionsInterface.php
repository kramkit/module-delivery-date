<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api\Data;

/** @api */
interface AppointmentOptionsInterface
{
    /** @return int */
    public function getRevision(): int;

    /** @return string */
    public function getTimezone(): string;

    /** @return \KramKit\DeliveryDate\Api\Data\AppointmentDayInterface[] */
    public function getDays(): array;
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api\Data;

/** @api */
interface AppointmentInterface
{
    /** @return string */
    public function getDate(): string;

    /** @return string */
    public function getSlot(): string;

    /** @return string */
    public function getTimezone(): string;

    /** @return int */
    public function getRevision(): int;

    /** @return bool */
    public function getCanReschedule(): bool;
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api\Data;

/** @api */
interface DeliverySelectionInterface
{
    /** @return string */
    public function getDate(): string;

    /** @return string */
    public function getSlot(): string;

    /** @return string */
    public function getNote(): string;

    /** @return string */
    public function getMethod(): string;

    /**
     * Remaining temporary checkout hold duration; 0 when no hold is active.
     *
     * @return int
     */
    public function getHoldSeconds(): int;
}

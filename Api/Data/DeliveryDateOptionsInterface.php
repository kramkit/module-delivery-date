<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api\Data;

/** @api */
interface DeliveryDateOptionsInterface
{
    /** @return bool */
    public function getEnabled(): bool;

    /** @return bool */
    public function getRequired(): bool;

    /** @return bool */
    public function getAllowNote(): bool;

    /** @return string */
    public function getTimezone(): string;

    /** @return \KramKit\DeliveryDate\Api\Data\DeliveryDayInterface[] */
    public function getDays(): array;

    /** @return \KramKit\DeliveryDate\Api\Data\DeliverySelectionInterface|null */
    public function getSelection(): ?DeliverySelectionInterface;
}

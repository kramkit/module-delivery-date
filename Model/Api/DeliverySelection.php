<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\Data\DeliverySelectionInterface;

final readonly class DeliverySelection implements DeliverySelectionInterface
{
    public function __construct(private array $selection)
    {
    }

    public function getDate(): string
    {
        return $this->selection['date'];
    }

    public function getSlot(): string
    {
        return $this->selection['slot'];
    }

    public function getNote(): string
    {
        return $this->selection['note'];
    }

    public function getMethod(): string
    {
        return $this->selection['method'];
    }

    public function getHoldSeconds(): int
    {
        return (int)($this->selection['hold_seconds'] ?? 0);
    }
}

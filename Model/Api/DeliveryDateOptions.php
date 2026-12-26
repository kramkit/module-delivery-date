<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\Data\DeliveryDateOptionsInterface;
use KramKit\DeliveryDate\Api\Data\DeliverySelectionInterface;

final readonly class DeliveryDateOptions implements DeliveryDateOptionsInterface
{
    private array $days;
    private ?DeliverySelectionInterface $selection;

    public function __construct(private array $options)
    {
        $this->days = array_map(static fn (array $day): DeliveryDay => new DeliveryDay($day), $options['days']);
        $this->selection = $options['selection'] === null ? null : new DeliverySelection($options['selection']);
    }

    public function getEnabled(): bool
    {
        return $this->options['enabled'];
    }

    public function getRequired(): bool
    {
        return $this->options['required'];
    }

    public function getAllowNote(): bool
    {
        return $this->options['allowNote'];
    }

    public function getTimezone(): string
    {
        return $this->options['timezone'];
    }

    public function getDays(): array
    {
        return $this->days;
    }

    public function getSelection(): ?DeliverySelectionInterface
    {
        return $this->selection;
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Load;

use InvalidArgumentException;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order\Item as OrderItem;

final readonly class Demand
{
    public const MASS_SCALE = 1_000_000_000_000;

    /** @param int $mass Mass in increments of 10^-12 kg. */
    public function __construct(public int $mass = 0, public int $minutes = 0)
    {
        if ($mass < 0 || $minutes < 0) {
            throw new InvalidArgumentException('Workload mass and handling minutes must be non-negative.');
        }
    }

    /** @param QuoteItem[] $items All quote items, including child items. */
    public static function fromQuote(array $items, Policy $policy, string $weightUnit = 'kgs'): self
    {
        return self::fromItems($items, $policy, $weightUnit);
    }

    /** @param OrderItem[] $items All order items, including child items. */
    public static function fromOrder(array $items, Policy $policy, string $weightUnit = 'kgs'): self
    {
        return self::fromItems($items, $policy, $weightUnit);
    }

    public static function forProduct(
        string $sku,
        string|int|float|null $weight,
        Policy $policy,
        string $weightUnit = 'kgs',
        string|int|float $qty = 1
    ): self {
        $weightUnit = FixedDecimal::weightUnit($weightUnit);
        $qty = FixedDecimal::units($qty);
        if ($qty === 0) {
            return new self();
        }
        $mass = FixedDecimal::product(self::weight($weight), $qty);
        $minutes = FixedDecimal::product($policy->perUnitMinutes($sku), $qty);
        return self::fromTotals($mass, $minutes, $policy, $weightUnit);
    }

    /** @param array<QuoteItem|OrderItem> $items */
    private static function fromItems(array $items, Policy $policy, string $weightUnit): self
    {
        $weightUnit = FixedDecimal::weightUnit($weightUnit);
        $itemsByObject = [];
        $itemsById = [];
        foreach ($items as $item) {
            $itemsByObject[spl_object_id($item)] = $item;
            if ($item->getId()) {
                $itemsById[$item->getId()] = $item;
            }
        }

        $physical = [];
        $separateParents = [];
        foreach ($itemsByObject as $item) {
            if ($item->isDeleted() || self::isVirtual($item)) {
                continue;
            }
            $parentId = $item->getParentItemId();
            $parent = ($parentId ? $itemsById[$parentId] ?? null : null) ?? $item->getParentItem();
            if (($parentId && $parent === null) || ($parent !== null && !isset($itemsByObject[spl_object_id($parent)]))) {
                throw new InvalidArgumentException('A child item is missing its parent delivery item.');
            }
            if ($parent !== null && ($parent->isDeleted() || self::isVirtual($parent) || !$parent->isShipSeparately())) {
                continue;
            }

            $qty = self::quantity($item, $parent);
            if ($qty === 0) {
                continue;
            }
            if ($parent !== null) {
                $separateParents[spl_object_id($parent)] = true;
            }
            $physical[] = [$item, $qty, $parent];
        }

        $mass = $minutes = [0, 0];
        foreach ($physical as [$item, $qty, $parent]) {
            if ($parent === null) {
                // Magento keeps the configured shipment weight on the parent quote and order item.
                $mass = FixedDecimal::total($mass, FixedDecimal::product(self::weight($item->getWeight()), $qty));
            }
            if (!isset($separateParents[spl_object_id($item)])) {
                $perUnit = $policy->perUnitMinutes((string)$item->getSku());
                $minutes = FixedDecimal::total($minutes, FixedDecimal::product($perUnit, $qty));
            }
        }
        return $physical === [] ? new self() : self::fromTotals($mass, $minutes, $policy, $weightUnit);
    }

    private static function isVirtual(QuoteItem|OrderItem $item): bool
    {
        return (bool)$item->getIsVirtual() || in_array($item->getProductType(), ['virtual', 'downloadable'], true);
    }

    private static function quantity(QuoteItem|OrderItem $item, QuoteItem|OrderItem|null $parent): int
    {
        if ($item instanceof OrderItem) {
            return FixedDecimal::units($item->getQtyOrdered());
        }
        $qty = FixedDecimal::units($item->getQty());
        if ($parent instanceof QuoteItem) {
            // Quote children carry quantity per parent. Magento converts it to total quantity on the order.
            [$qty, $remainder] = FixedDecimal::product($qty, FixedDecimal::units($parent->getQty()));
            return FixedDecimal::add($qty, $remainder >= intdiv(FixedDecimal::SCALE, 2) ? 1 : 0);
        }
        return $qty;
    }

    private static function weight(mixed $weight): int
    {
        return $weight === null || $weight === '' ? 0 : FixedDecimal::units($weight);
    }

    /** @param array{int, int} $mass @param array{int, int} $minutes */
    private static function fromTotals(array $mass, array $minutes, Policy $policy, string $weightUnit): self
    {
        return new self(
            FixedDecimal::kilograms($mass, $weightUnit),
            FixedDecimal::add($policy->baseMinutes(), FixedDecimal::add($minutes[0], $minutes[1] > 0 ? 1 : 0))
        );
    }
}

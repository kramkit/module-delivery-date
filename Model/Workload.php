<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

/** Resolve a request in its source store's units, then compare it with the owner's capacity. */
final readonly class Workload
{
    public const MASS = 'kramkit_delivery_mass';
    public const MINUTES = 'kramkit_delivery_minutes';

    public Demand $demand;

    public function __construct(
        public Policy $policy,
        private string $sourceUnit,
        ?Demand $demand = null
    ) {
        $this->demand = $demand ?? new Demand();
    }

    public function example(string $weight, array $skus, ?string $minutes): self
    {
        if (!preg_match('/^\d+(?:\.\d{1,4})?$/D', $weight)) {
            throw new InvalidArgumentException('Enter a non-negative weight with up to four decimal places.');
        }
        $demand = Demand::forProduct('', $weight, $this->policy, $this->sourceUnit);
        if ($minutes === null) {
            $time = $this->policy->baseMinutes();
            foreach ($skus as $sku) {
                $addition = $this->policy->perUnitMinutes($sku);
                if ($time > PHP_INT_MAX - $addition) {
                    throw new InvalidArgumentException('Handling time is too large.');
                }
                $time += $addition;
            }
        } elseif (preg_match('/^(?:0|[1-9][0-9]{0,8})$/D', $minutes)) {
            $time = (int)$minutes;
        } else {
            throw new InvalidArgumentException('Enter a non-negative whole number of handling minutes.');
        }
        return new self($this->policy, $this->sourceUnit, new Demand($demand->mass, $time));
    }

    public function forQuote(Quote $quote): self
    {
        return $this->measure(fn () => Demand::fromQuote($quote->getAllItems(), $this->policy, $this->sourceUnit));
    }

    public function forProduct(Product $product, string $qty = '1'): self
    {
        return $this->measure(fn () => Demand::forProduct(
            (string)$product->getSku(), $product->getWeight(), $this->policy, $this->sourceUnit, $qty
        ));
    }

    public function forOrder(Order $order, bool $useSnapshot = true): self
    {
        $mass = $order->getData(self::MASS);
        $minutes = $order->getData(self::MINUTES);
        if ($useSnapshot && $mass !== null && $minutes !== null) {
            return new self($this->policy, $this->sourceUnit, new Demand((int)$mass, (int)$minutes));
        }
        return $this->measure(fn () => Demand::fromOrder($order->getAllItems(), $this->policy, $this->sourceUnit));
    }

    private function measure(callable $resolve): self
    {
        try {
            return new self($this->policy, $this->sourceUnit, $resolve());
        } catch (InvalidArgumentException $error) {
            throw new LocalizedException(__('We could not check delivery capacity for these items. Contact the store.'), $error);
        }
    }

    public function snapshot(): array
    {
        return [self::MASS => $this->demand->mass, self::MINUTES => $this->demand->minutes];
    }

    /** Keep the checkout response independent of vehicle capacity and individual item weights. */
    public function filter(array $days, array $counts): array
    {
        foreach ($days as $key => $day) {
            $days[$key] = $this->filterDay($day, $counts);
        }
        return $days;
    }

    /** Filter a calendar day using the same date-keyed counts accepted by filter(). */
    public function filterDay(array $day, array $counts): array
    {
        if (!$day['slots']) {
            return $day;
        }
        $date = $day['date'];
        $weekday = Policy::weekday($date);
        $booked = $counts[$date] ?? [];
        $reason = $this->blocked($this->policy->dayLimitsForWeekday($weekday), $booked['load'] ?? []);
        if ($reason !== '') {
            $day['reason'] = $reason;
            $day['slots'] = [];
            return $day;
        }
        $available = [];
        foreach ($day['slots'] as $slot) {
            $id = $slot['id'];
            $block = $id === '' ? '' : $this->blocked(
                $this->policy->windowLimitsForWeekday($weekday, $id),
                $booked['window_load'][$id] ?? []
            );
            if ($block === '') {
                $available[] = $slot;
            } elseif ($reason === '' || $block === 'capacity_review') {
                $reason = $block;
            }
        }
        $day['slots'] = $available;
        if (!$available) {
            $day['reason'] = $reason;
        }
        return $day;
    }

    private function blocked(array $limits, array $used): string
    {
        if (($used['missing'] ?? 0) > 0 && ($limits['mass'] !== null || $limits['minutes'] !== null)) {
            return 'capacity_review';
        }
        if ($limits['mass'] !== null && $this->demand->mass > $limits['mass'] - ($used['mass'] ?? 0)) {
            return 'mass';
        }
        if ($limits['minutes'] !== null && $this->demand->minutes > $limits['minutes'] - ($used['minutes'] ?? 0)) {
            return 'handling';
        }
        return '';
    }

    public static function add(array &$usage, int $mass, int $minutes, int $missing): void
    {
        foreach (['mass' => $mass, 'minutes' => $minutes, 'missing' => $missing] as $key => $amount) {
            $usage[$key] = min(PHP_INT_MAX, ($usage[$key] ?? 0) + $amount);
        }
    }
}

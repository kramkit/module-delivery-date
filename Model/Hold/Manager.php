<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Hold;

use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\DayLock;
use KramKit\DeliveryDate\Model\Selection;
use KramKit\DeliveryDate\Model\Workload;
use Magento\Quote\Model\Quote;
use Psr\Log\LoggerInterface;

class Manager
{
    public function __construct(
        private readonly Config $config,
        private readonly Storage $storage,
        private readonly DayLock $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Acquire before opening the quote transaction so competing capacity reads see the committed hold. */
    public function guard(int $storeId, string $date, callable $save): mixed
    {
        if ($this->config->holdMinutes($storeId) === 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            return $save();
        }
        return $this->locks->execute($storeId, $date, $save);
    }

    /** Call only after validating the choice under the target date lock. */
    public function record(Quote $quote, Selection $choice, Schedule $schedule, ?Workload $load): int
    {
        $store = (int)$quote->getStoreId();
        $minutes = $this->config->holdMinutes($store);
        if ($minutes === 0 || !$quote->getId()) {
            return 0;
        }
        if (!$this->limited($schedule, $choice, $load)) {
            $this->release($quote);
            return 0;
        }
        $expiry = $this->storage->put(
            (int)$quote->getId(), $store, $choice->date, $choice->slot, $load, $minutes
        );
        return max(0, $expiry - time());
    }

    public function remaining(Quote $quote, string $method, Selection $choice): int
    {
        $store = (int)$quote->getStoreId();
        if (!$quote->getId() || !$this->config->holdMinutes($store)
            || $method !== (string)$quote->getShippingAddress()->getShippingMethod()
        ) {
            return 0;
        }
        $expiry = $this->storage->expiry(
            (int)$quote->getId(), $store, $choice->date, $choice->slot,
            $this->config->workload($store)?->forQuote($quote)
        );
        return max(0, (int)$expiry - time());
    }

    public function release(Quote $quote): void
    {
        if ($quote->getId() && $this->config->holdMinutes((int)$quote->getStoreId())) {
            $this->storage->release((int)$quote->getId());
        }
    }

    public function converted(Quote $quote): void
    {
        try {
            $this->release($quote);
        } catch (\Throwable $error) {
            // The capacity query also ignores converted holds. Never prompt a second payment.
            $this->logger->error('Could not remove a converted delivery hold.', ['exception' => $error]);
        }
    }

    private function limited(Schedule $schedule, Selection $choice, ?Workload $load): bool
    {
        $day = $schedule->onDate($choice->date);
        if ($day->dayLimit > 0) {
            return true;
        }
        foreach ($day->slots as $slot) {
            if ($slot['id'] === $choice->slot && $slot['limit'] > 0) {
                return true;
            }
        }
        if ($load) {
            $dayLimits = $load->policy->dayLimits($choice->date);
            $windowLimits = $load->policy->windowLimits($choice->date, $choice->slot);
            foreach ([$dayLimits, $windowLimits] as $limits) {
                if ($limits['mass'] !== null || $limits['minutes'] !== null) {
                    return true;
                }
            }
        }
        return false;
    }
}

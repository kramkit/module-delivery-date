<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

class DayLock
{
    public function __construct(
        private readonly Config $config,
        private readonly LockManagerInterface $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(int $storeId, string $date, callable $action): mixed
    {
        return $this->executeMany($storeId, [$date], $action);
    }

    /** Acquire shared calendar locks in a stable order, with one waiting budget per request. */
    public function executeMany(int $storeId, array $dates, callable $action): mixed
    {
        $owner = $this->config->owner($storeId);
        $dates = array_unique($dates);
        sort($dates, SORT_STRING);
        $held = [];
        $until = hrtime(true) + 5_000_000_000;
        try {
            foreach ($dates as $date) {
                $key = 'kramkit_delivery_' . $owner . '_' . $date;
                $timeout = max(0, (int)ceil(($until - hrtime(true)) / 1_000_000_000));
                if (!$this->locks->lock($key, $timeout)) {
                    throw new LocalizedException(__('Delivery capacity is being updated. Please try again.'));
                }
                $held[] = $key;
            }
            return $action();
        } finally {
            foreach (array_reverse($held) as $key) {
                try {
                    if (!$this->locks->unlock($key)) {
                        $this->logger->warning('Unable to release the delivery date lock.', ['lock' => $key]);
                    }
                } catch (\Throwable $error) {
                    // A cleanup problem must not turn a completed payment into a shopper retry.
                    $this->logger->error('Delivery date lock release failed.', ['exception' => $error]);
                }
            }
        }
    }
}

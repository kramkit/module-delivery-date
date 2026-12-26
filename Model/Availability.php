<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use Magento\Framework\Exception\LocalizedException;

class Availability
{
    private const ESTIMATE_DAYS = 7;

    public function __construct(
        private readonly Config $config,
        private readonly Calendar $calendar,
        private readonly Capacity $capacity
    ) {
    }

    public function limited(Schedule $schedule): bool
    {
        return $schedule->hasLimits();
    }

    /** Read each active capacity source once for the requested range. */
    public function days(
        int $storeId,
        Schedule $schedule,
        ?string $date = null,
        ?int $exclude = null,
        ?Workload $workload = null,
        ?int $excludeQuoteId = null
    ): array {
        $now = new DateTimeImmutable('now', $this->config->timezone($storeId));
        $today = $this->civilDate($now);
        $last = $today->modify('+' . ($schedule->horizon - 1) . ' days')->format('Y-m-d');
        if ($date !== null && ($date < $today->format('Y-m-d') || $date > $last)) {
            return [];
        }
        $counts = $this->counts(
            $storeId, $schedule, $date ?? $today->format('Y-m-d'), $date ?? $last, $exclude, $workload, $excludeQuoteId
        );
        $days = [];
        foreach ($this->calendar->iterate($schedule, $now, $counts, $date) as $day) {
            $days[] = $workload ? $workload->filterDay($day, $counts) : $day;
        }
        return $days;
    }

    /** Check a week beyond the minimum lead first. Read the remaining horizon only if that week is full. */
    public function firstDate(
        int $storeId,
        Schedule $schedule,
        ?Workload $workload = null,
        ?int $excludeQuoteId = null
    ): ?string {
        if ($schedule->leadDays >= $schedule->horizon) {
            return null;
        }
        $now = new DateTimeImmutable('now', $this->config->timezone($storeId));
        $today = $this->civilDate($now);
        $last = $schedule->horizon - 1;
        $start = $schedule->leadDays;
        $stop = min($last, $start + self::ESTIMATE_DAYS - 1);
        while ($start <= $last) {
            $from = $today->modify("+$start days")->format('Y-m-d');
            $through = $today->modify("+$stop days")->format('Y-m-d');
            $counts = $this->counts($storeId, $schedule, $from, $through, null, $workload, $excludeQuoteId);
            foreach ($this->calendar->iterate($schedule, $now, $counts) as $day) {
                if ($day['date'] > $through) {
                    break;
                }
                if ($day['date'] < $from || !$day['slots']) {
                    continue;
                }
                if (!$workload || $workload->filterDay($day, $counts)['slots']) {
                    return $day['date'];
                }
            }
            $start = $stop + 1;
            $stop = $last;
        }
        return null;
    }

    public function assertAvailable(
        int $storeId,
        Schedule $schedule,
        string $date,
        string $slot,
        ?int $exclude = null,
        ?Workload $workload = null,
        ?int $excludeQuoteId = null
    ): void {
        $day = $this->days($storeId, $schedule, $date, $exclude, $workload, $excludeQuoteId)[0] ?? null;
        if ($day && $day['date'] === $date && in_array($slot, array_column($day['slots'], 'id'), true)) {
            return;
        }
        throw new LocalizedException(
            $exclude === null
                ? __('That delivery time is no longer available. Return to shipping and refresh delivery dates.')
                : __('That time is no longer available. Reload the order to choose another delivery time.')
        );
    }

    private function counts(
        int $storeId,
        Schedule $schedule,
        string $from,
        string $through,
        ?int $exclude,
        ?Workload $workload,
        ?int $excludeQuoteId
    ): array {
        if (!$workload && !$this->limited($schedule)) {
            return [];
        }
        $counts = $this->capacity->counts($storeId, $from, $through, $exclude, $workload !== null);
        if ($this->config->holdMinutes($storeId)) {
            $counts = $this->capacity->withHolds(
                $counts, $storeId, $from, $through, $workload !== null, $excludeQuoteId
            );
        }
        return $counts;
    }

    /** Match the calendar's date arithmetic even if a local date is skipped. */
    private function civilDate(DateTimeImmutable $now): DateTimeImmutable
    {
        return new DateTimeImmutable($now->format('Y-m-d'), new DateTimeZone('UTC'));
    }
}

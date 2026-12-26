<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

use DateTimeImmutable;
use DateTimeZone;

/** Resolves a civil date's clock times to instants in the store's timezone. */
final class LocalDay
{
    private const DAY_SECONDS = 86400;

    private readonly int $midnight;

    /** @var list<array{start: int, end: int, offset: int}> */
    private readonly array $periods;

    /**
     * @param DateTimeImmutable $date Civil date represented as midnight UTC.
     * @param ?list<array{start: int, end: int, offset: int}> $periods Periods covering this date.
     */
    public function __construct(DateTimeImmutable $date, DateTimeZone $timezone, ?array $periods = null)
    {
        $this->midnight = $date->getTimestamp();
        $this->periods = $periods ?? self::periods($date, $timezone, 1);
    }

    /** @return list<array{start: int, end: int, offset: int}> */
    public static function periods(DateTimeImmutable $firstDate, DateTimeZone $timezone, int $days): array
    {
        // Include complete dates even when a transition moves the clock across midnight.
        $midnight = $firstDate->getTimestamp();
        $start = $midnight - 2 * self::DAY_SECONDS;
        $end = $midnight + ($days + 2) * self::DAY_SECONDS;
        $transitions = $timezone->getTransitions($start, $end);
        if ($transitions === false) {
            $transitions = [['ts' => $start, 'offset' => $timezone->getOffset($firstDate)]];
        }

        $periods = [];
        foreach ($transitions as $i => $transition) {
            $offset = $transition['offset'];
            $periods[] = [
                'start' => $transition['ts'] + $offset,
                'end' => ($transitions[$i + 1]['ts'] ?? $end) + $offset,
                'offset' => $offset,
            ];
        }
        return $periods;
    }

    public function exists(): bool
    {
        foreach ($this->periods as $period) {
            if ($period['start'] < $this->midnight + self::DAY_SECONDS && $period['end'] > $this->midnight) {
                return true;
            }
        }

        return false;
    }

    /** Every wall-clock minute exists when an offset period covers the whole civil date. */
    public function hasContinuousTime(): bool
    {
        foreach ($this->periods as $period) {
            if ($period['start'] <= $this->midnight && $period['end'] >= $this->midnight + self::DAY_SECONDS) {
                return true;
            }
        }

        return false;
    }

    /** Returns the first occurrence of a repeated time and optionally advances through a clock gap. */
    public function instant(int $minute, bool $advanceThroughGap = false): ?int
    {
        $time = $this->midnight + $minute * 60;
        $nextPeriod = null;
        foreach ($this->periods as $period) {
            if ($time >= $period['start'] && $time < $period['end']) {
                return $time - $period['offset'];
            }

            if ($period['start'] > $time && ($nextPeriod === null || $period['start'] < $nextPeriod['start'])) {
                $nextPeriod = $period;
            }
        }

        return $advanceThroughGap && $nextPeriod !== null ? $nextPeriod['start'] - $nextPeriod['offset'] : null;
    }
}

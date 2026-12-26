<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Recovery;

use DateTimeImmutable;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Workload;

final class Allocator
{
    // Calendar windows are HH:MM-HH:MM. A blank token represents a date-only destination.
    public const WINDOW_LENGTH = 11;

    public function __construct(private readonly Calendar $calendar)
    {
    }

    /**
     * Each restricted schedule and workload uses the capacity settings of the same fleet.
     * The destination range is inclusive and begins after the common source date.
     *
     * @param array<int, array{schedule: Schedule, workload: ?Workload, slot: string}> $requests
     * @return array{assignments: array<int, array{date: string, slot: string}>, issues: array<int, string>}
     */
    public function allocate(
        array $requests,
        array $counts,
        DateTimeImmutable $now,
        string $from,
        string $through,
        bool $preferSame
    ): array {
        $choices = $issues = $dayStops = $windowStops = [];
        $previous = null;
        foreach ($requests as $id => ['schedule' => $schedule, 'workload' => $workload, 'slot' => $slot]) {
            $preferredSlot = $preferSame ? $slot : null;
            $settings = [$schedule, $workload, $preferredSlot];
            if ($settings != $previous) {
                $options = $this->choices(
                    $schedule, $workload, $counts, $now, $from, $through, $preferredSlot, $dayStops, $windowStops
                );
                $previous = $settings;
            }
            $issues[$id] = $options['open'] ? 'capacity' : 'no_availability';
            if ($options['count'] > 0) {
                $choices[$id] = $options + ['workload' => $workload, 'slot' => $slot];
            }
        }

        uksort($choices, static fn (int $a, int $b): int =>
            [$choices[$a]['count'], count($choices[$a]['dates']), $a]
            <=> [$choices[$b]['count'], count($choices[$b]['dates']), $b]
        );
        $search = new AllocationSearch($choices, $counts, $dayStops, $windowStops);
        $assignments = $search->solve();
        foreach ($choices as $id => $options) {
            if (isset($assignments[$id])) {
                unset($issues[$id]);
            } elseif ($search->limited()) {
                $issues[$id] = 'search_limit';
            }
        }

        ksort($assignments, SORT_NUMERIC);
        ksort($issues, SORT_NUMERIC);
        return ['assignments' => $assignments, 'issues' => $issues];
    }

    /**
     * Store window IDs in fixed-width strings to keep dense 90-day schedules compact.
     *
     * @return array{open: bool, count: int, dates: array<string, string>, preferred: list<string>}
     */
    private function choices(
        Schedule $schedule,
        ?Workload $workload,
        array $counts,
        DateTimeImmutable $now,
        string $from,
        string $through,
        ?string $preferredSlot,
        array &$dayStops,
        array &$windowStops
    ): array {
        $open = false;
        $count = 0;
        $dates = $preferred = [];
        foreach ($this->calendar->days($schedule, $now) as $day) {
            $date = $day['date'];
            if ($date < $from || $date > $through || $day['slots'] === []) {
                continue;
            }

            $open = true;
            $booked = $counts[$date] ?? [];
            $dayLimit = $schedule->onDate($date)->dayLimit;
            $remaining = $dayLimit > 0 ? $dayLimit - ($booked['total'] ?? 0) : PHP_INT_MAX;
            if ($remaining <= 0) {
                continue;
            }

            $slots = $workload === null ? $day['slots'] : $workload->filter([$day], $counts)[0]['slots'];
            foreach ($slots as ['id' => $slot, 'limit' => $limit]) {
                $remainingWindow = $limit > 0 ? $limit - ($booked['slots'][$slot] ?? 0) : PHP_INT_MAX;
                if ($remainingWindow <= 0) {
                    continue;
                }

                $dayStops[$date] = $remaining;
                $windowStops[$date][$slot] = $remainingWindow;
                $dates[$date] ??= '';
                $count++;
                if ($slot === $preferredSlot) {
                    $preferred[] = $date;
                } else {
                    $dates[$date] .= str_pad($slot, self::WINDOW_LENGTH);
                }
            }
        }

        return ['open' => $open, 'count' => $count, 'dates' => $dates, 'preferred' => $preferred];
    }
}

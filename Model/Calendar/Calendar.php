<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Generator;

final class Calendar
{
    /**
     * @param array<string, array{total?: int, slots?: array<string, int>}> $counts
     * @return list<array{date: string, reason: string, slots: list<array{id: string, limit: int}>}>
     */
    public function days(Schedule $schedule, DateTimeImmutable $now, array $counts = []): array
    {
        return iterator_to_array($this->iterate($schedule, $now, $counts), false);
    }

    /**
     * @param array<string, array{total?: int, slots?: array<string, int>}> $counts
     * @return Generator<int, array{date: string, reason: string, slots: list<array{id: string, limit: int}>}>
     */
    public function iterate(
        Schedule $schedule,
        DateTimeImmutable $now,
        array $counts = [],
        ?string $onlyDate = null
    ): Generator
    {
        // Iterate civil dates in UTC so a local clock change cannot shift a horizon boundary.
        $utc = new DateTimeZone('UTC');
        $date = new DateTimeImmutable($now->format('Y-m-d'), $utc);
        $lastIndex = $schedule->horizon - 1;
        $target = null;
        if ($onlyDate !== null) {
            if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $onlyDate) !== 1) {
                return;
            }
            $target = DateTimeImmutable::createFromFormat('!Y-m-d', $onlyDate, $utc);
            if ($target === false || $target->format('Y-m-d') !== $onlyDate) {
                return;
            }
            $distance = $date->diff($target);
            if ($distance->invert || $distance->days > $lastIndex) {
                return;
            }
            $lastIndex = (int) $distance->days;
        }

        $timezone = $now->getTimezone();
        $periods = LocalDay::periods($date, $timezone, $lastIndex + 1);
        $timestamp = $now->getTimestamp();
        $leadDays = $schedule->leadDays;
        $workingDays = 0;

        for ($i = 0; $i <= $lastIndex; $i++, $date = $date->modify('+1 day')) {
            // Today's cutoff is the only event that can increase the remaining lead.
            if ($target !== null && $i > 0 && $workingDays >= $leadDays) {
                $date = $target;
                $i = $lastIndex;
            }
            $emit = $target === null || $i === $lastIndex;
            $key = $date->format('Y-m-d');
            $weekday = (int) $date->format('N');
            $daily = $schedule->onDate($key, $weekday);
            $localDay = in_array($weekday, $daily->weekdays, true) ? new LocalDay($date, $timezone, $periods) : null;
            $slots = [];
            if ($localDay === null || !$localDay->exists()) {
                $reason = 'closed';
            } elseif ($daily->isBlackout($key)) {
                $reason = 'blackout';
            } else {
                $today = $i === 0;
                $cutoff = $today && $daily->cutoff !== null ? $localDay->instant($daily->cutoff, true) : null;
                $afterCutoff = $cutoff !== null && $timestamp >= $cutoff;
                if ($afterCutoff) {
                    $leadDays++;
                }

                $belowLead = $workingDays++ < $leadDays;
                if (!$emit) {
                    continue;
                }
                $dayCounts = $counts[$key] ?? [];
                if ($belowLead) {
                    $reason = $afterCutoff ? 'cutoff' : 'lead';
                } elseif (ServicePlan::incompatible($daily)) {
                    $reason = 'incompatible';
                } elseif ($daily->deliveryDays && !in_array($weekday, $daily->deliveryDays, true)) {
                    $reason = 'route';
                } elseif ($daily->dayLimit > 0 && ($dayCounts['total'] ?? 0) >= $daily->dayLimit) {
                    $reason = 'full';
                } else {
                    [$reason, $slots] = $this->slots(
                        $daily,
                        $localDay,
                        $weekday,
                        $today ? $timestamp : null,
                        $dayCounts['slots'] ?? []
                    );
                }
            }

            if ($emit) {
                yield ['date' => $key, 'reason' => $reason, 'slots' => $slots];
            }
        }
    }

    /**
     * @param array<string, int> $counts
     * @return array{string, list<array{id: string, limit: int}>}
     */
    private function slots(Schedule $schedule, LocalDay $date, int $weekday, ?int $now, array $counts): array
    {
        if ($schedule->slots === []) {
            return $schedule->windowStarts ? ['no_slots', []] : ['', [['id' => '', 'limit' => 0]]];
        }

        $slots = [];
        $reason = 'no_slots';
        $resolveTimes = $now !== null || !$date->hasContinuousTime();
        foreach ($schedule->slots as $slot) {
            if (!in_array($weekday, $slot['weekdays'], true)
                || ($schedule->windowStarts && !in_array(substr($slot['id'], 0, 5), $schedule->windowStarts, true))
            ) {
                continue;
            }

            if ($resolveTimes) {
                $start = $date->instant($slot['start']);
                if ($start === null || $date->instant($slot['end']) === null) {
                    continue;
                }

                if ($now !== null && $start <= $now) {
                    if ($reason === 'no_slots') {
                        $reason = 'elapsed';
                    }
                    continue;
                }
            }

            $reason = 'full';
            if ($slot['limit'] === 0 || ($counts[$slot['id']] ?? 0) < $slot['limit']) {
                $slots[] = ['id' => $slot['id'], 'limit' => $slot['limit']];
            }
        }

        return [$slots === [] ? $reason : '', $slots];
    }
}

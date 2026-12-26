<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Preview;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\LocalDay;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Load\Policy;

class BookingImpact
{
    /**
     * @param array<string, array{total: int, slots: array<string, int>}> $counts
     * @return list<array{date: string, closed: int, changed_windows: int, daily_excess: int, window_excess: int}>
     */
    public function compare(Schedule $saved, Schedule $proposed, array $counts, DateTimeZone $timezone): array
    {
        ksort($counts);
        $impacts = [];
        foreach ($counts as $date => $count) {
            $civilDate = new DateTimeImmutable($date, new DateTimeZone('UTC'));
            $weekday = (int)$civilDate->format('N');
            $oldDate = $saved->onDate($date, $weekday);
            $newDate = $proposed->onDate($date, $weekday);
            $oldWindows = $this->windows($oldDate, $civilDate, $timezone);
            if ($oldWindows === []) {
                continue;
            }

            $newWindows = $this->windows($newDate, $civilDate, $timezone);
            $closed = $changed = $dailyExcess = $windowExcess = 0;
            if ($newWindows === []) {
                $closed = $count['total'];
            } else {
                $dailyExcess = $this->additionalExcess($count['total'], $oldDate->dayLimit, $newDate->dayLimit);
                foreach (array_intersect_key($count['slots'], $oldWindows) as $id => $used) {
                    if (!isset($newWindows[$id])) {
                        $changed += $used;
                        continue;
                    }

                    $windowExcess += $this->additionalExcess($used, $oldWindows[$id], $newWindows[$id]);
                }
            }

            if ($closed || $changed || $dailyExcess || $windowExcess) {
                $impacts[] = [
                    'date' => $date,
                    'closed' => $closed,
                    'changed_windows' => $changed,
                    'daily_excess' => $dailyExcess,
                    'window_excess' => $windowExcess,
                ];
            }
        }

        return $impacts;
    }

    /** Show every outstanding load issue under the proposed rules, including dates beyond the draft horizon. */
    public function workload(Policy $policy, array $counts): array
    {
        ksort($counts);
        $warnings = [];
        foreach ($counts as $date => $count) {
            $usage = $count['load'] ?? [];
            if (!empty($usage['missing'])) {
                $warnings[] = [
                    'date' => $date, 'slot' => '', 'dimension' => 'missing',
                    'used' => (string)$usage['missing'], 'limit' => null,
                ];
            }
            $windows = $count['window_load'] ?? [];
            ksort($windows);
            foreach (['' => $usage] + $windows as $slot => $values) {
                $limits = $slot === '' ? $policy->dayLimits($date) : $policy->windowLimits($date, $slot);
                foreach ($limits as $dimension => $limit) {
                    $used = $values[$dimension] ?? 0;
                    if ($limit !== null && $used > $limit) {
                        $warnings[] = [
                            'date' => $date, 'slot' => $slot, 'dimension' => $dimension,
                            'used' => $dimension === 'mass' ? $policy->formatMass($used) : (string)$used,
                            'limit' => $dimension === 'mass' ? $policy->formatMass($limit) : (string)$limit,
                        ];
                    }
                }
            }
        }
        return $warnings;
    }

    /** @return array<string, int> Window ID and its order limit. */
    private function windows(Schedule $schedule, DateTimeImmutable $date, DateTimeZone $timezone): array
    {
        $weekday = (int)$date->format('N');
        $localDay = new LocalDay($date, $timezone);
        if (!in_array($weekday, $schedule->weekdays, true)
            || $schedule->isBlackout($date->format('Y-m-d'))
            || !$localDay->exists()
        ) {
            return [];
        }

        if ($schedule->slots === []) {
            return ['' => 0];
        }

        $windows = [];
        foreach ($schedule->slots as $slot) {
            if (in_array($weekday, $slot['weekdays'], true)
                && $localDay->instant($slot['start']) !== null
                && $localDay->instant($slot['end']) !== null
            ) {
                $windows[$slot['id']] = $slot['limit'];
            }
        }

        return $windows;
    }

    private function additionalExcess(int $used, int $before, int $after): int
    {
        $previous = $before === 0 ? 0 : max(0, $used - $before);
        $proposed = $after === 0 ? 0 : max(0, $used - $after);

        return max(0, $proposed - $previous);
    }
}

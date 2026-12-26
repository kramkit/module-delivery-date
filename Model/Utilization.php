<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\LocalDay;
use KramKit\DeliveryDate\Model\Calendar\Schedule;

/** Use the same daily and window ceilings as booking, including commitments outside the new timetable. */
final class Utilization
{
    public function summarize(
        Schedule $calendar,
        string $date,
        ?Workload $workload,
        array $counts,
        ?DateTimeZone $timezone = null
    ): array {
        $utc = new DateTimeZone('UTC');
        $civil = new DateTimeImmutable($date, $utc);
        $weekday = (int)$civil->format('N');
        $schedule = $calendar->onDate($date, $weekday);
        $local = new LocalDay($civil, $timezone ?? $utc);
        $closure = match (true) {
            !$local->exists() => 'date_missing',
            $schedule->isBlackout($date) => 'blackout',
            !in_array($weekday, $schedule->weekdays, true) => 'closed_weekday',
            default => null,
        };
        $windows = [];
        $clockGaps = [];
        if ($closure === null && !$schedule->slots) {
            $windows[''] = 0;
        } elseif ($closure === null) {
            foreach ($schedule->slots as $slot) {
                if (!in_array($weekday, $slot['weekdays'], true)) {
                    continue;
                }
                if ($local->instant($slot['start']) === null || $local->instant($slot['end']) === null) {
                    $clockGaps[$slot['id']] = $slot['limit'];
                } else {
                    $windows[$slot['id']] = $slot['limit'];
                }
            }
        }
        $open = $windows !== [];
        foreach (array_keys($counts['slots'] ?? []) as $id) {
            $windows[$id] ??= $clockGaps[$id] ?? null;
        }
        ksort($windows);
        $day = $this->summary($counts['total'] ?? 0, $schedule->dayLimit, $counts['load'] ?? [], $workload, $date);
        $day['warning'] = $day['warning'] || ($closure !== null && $day['used'] > 0);
        foreach ($windows as $id => $limit) {
            $window = $this->summary(
                $counts['slots'][$id] ?? 0,
                $limit,
                $counts['window_load'][$id] ?? [],
                $workload,
                $date,
                (string)$id
            );
            $window['assignment'] = match (true) {
                $closure !== null => null,
                isset($clockGaps[$id]) => 'clock_gap',
                $limit === null => $id === '' ? 'window_required' : 'window_removed',
                default => null,
            };
            $window['warning'] = $window['warning'] || $window['assignment'] !== null;
            $windows[$id] = $window;
        }
        $review = $day['warning'] || in_array(true, array_column($windows, 'warning'), true);
        return $day + [
            'date' => $date,
            'open' => $open,
            'special' => $calendar->hasSpecialDate($date) && $closure === null,
            'closure' => $closure,
            'windows' => $windows,
            'review' => $review,
        ];
    }

    /** Returns only aggregate issues for a booked date. */
    public function conflicts(array $day): array
    {
        if ($day['used'] === 0) {
            return [];
        }

        $issues = [];
        if ($day['closure'] !== null) {
            $issues[] = ['type' => $day['closure'], 'used' => $day['used']];
        }
        if ($day['missing'] > 0) {
            $issues[] = ['type' => 'missing', 'used' => $day['missing']];
        }
        $this->addOverages($issues, $day, null);
        foreach ($day['windows'] as $id => $window) {
            if ($window['assignment'] !== null && $window['used'] > 0) {
                $issues[] = ['type' => $window['assignment'], 'slot' => (string)$id, 'used' => $window['used']];
            }
            $this->addOverages($issues, $window, (string)$id);
        }

        return $issues;
    }

    private function addOverages(array &$issues, array $summary, ?string $slot): void
    {
        $limit = $summary['limit'];
        if ($limit !== null && $limit > 0 && $summary['used'] > $limit) {
            $issues[] = ['type' => 'stops', 'slot' => $slot, 'used' => $summary['used'], 'limit' => $limit];
        }
        foreach ($summary['metrics'] as $type => $metric) {
            if ($metric['over']) {
                $issues[] = [
                    'type' => $type, 'slot' => $slot, 'used' => $metric['used'],
                    'limit' => $metric['limit'], 'unit' => $metric['unit'],
                ];
            }
        }
    }

    private function summary(
        int $used,
        ?int $limit,
        array $usage,
        ?Workload $load,
        string $date,
        ?string $slot = null
    ): array {
        $metrics = [];
        $missing = $load ? ($usage['missing'] ?? 0) : 0;
        $warning = $limit === null || ($limit > 0 && $used > $limit) || $missing > 0;
        if ($load && $slot !== '') {
            $policy = $load->policy;
            $limits = $slot === null ? $policy->dayLimits($date) : $policy->windowLimits($date, $slot);
            foreach (['mass', 'minutes'] as $key) {
                $value = $usage[$key] ?? 0;
                $max = $limits[$key];
                if ($max === null && $slot !== null && !$value) {
                    continue;
                }
                $over = $max !== null && $value > $max;
                $warning = $warning || $over;
                $format = static fn (int $n) => $key === 'mass' ? $policy->formatMass($n) : (string)$n;
                $metrics[$key] = [
                    'used' => $format($value),
                    'limit' => $max !== null ? $format($max) : null,
                    'remaining' => $max !== null && !$missing ? $format(max(0, $max - $value)) : null,
                    'unit' => $key === 'mass' ? ($policy->weightUnit() === 'lbs' ? __('lb') : __('kg')) : __('min'),
                    'over' => $over,
                    'percent' => $max ? min(100, (int)floor($value / $max * 100)) : null,
                ];
            }
        }
        return compact('used', 'limit', 'metrics', 'missing', 'warning');
    }
}

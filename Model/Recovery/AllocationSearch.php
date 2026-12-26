<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Recovery;

use Generator;
use KramKit\DeliveryDate\Model\Workload;

/** In-memory search state for a single allocation. */
final class AllocationSearch
{
    private const PROBE_LIMIT = 50000;

    private int $probes = 0;
    private bool $limited = false;
    private array $used = [];
    private array $assignments = [];
    private array $best = [];
    /** @var list<int> */
    private readonly array $orderIds;
    private readonly int $target;

    public function __construct(
        private readonly array $choices,
        private readonly array $counts,
        private readonly array $dayStops,
        private readonly array $windowStops
    ) {
        $this->orderIds = array_keys($choices);
        $this->target = $this->upperBound();
    }

    public function solve(): array
    {
        foreach ($this->orderIds as $id) {
            foreach ($this->destinations($id) as [$date, $slot]) {
                if ($this->fits($id, $date, $slot)) {
                    $this->place($id, $date, $slot);
                    break;
                }
                if ($this->limited) {
                    break 2;
                }
            }
        }

        $this->best = $this->assignments;
        if (count($this->best) < $this->target && !$this->limited) {
            $this->used = $this->assignments = [];
            $this->search(0);
        }

        return $this->best;
    }

    public function limited(): bool
    {
        return $this->limited;
    }

    private function upperBound(): int
    {
        $target = count($this->orderIds);
        $total = 0;
        foreach ($this->dayStops as $date => $dayStops) {
            $dayTarget = min($dayStops, $target - $total);
            $stops = 0;
            foreach ($this->windowStops[$date] as $windowStops) {
                $stops += min($windowStops, $dayTarget - $stops);
                if ($stops === $dayTarget) {
                    break;
                }
            }
            $total += $stops;
            if ($total === $target) {
                break;
            }
        }

        return $total;
    }

    private function search(int $index): void
    {
        $allocated = count($this->assignments);
        if ($allocated > count($this->best)) {
            $this->best = $this->assignments;
        }

        if (count($this->best) === $this->target || $allocated + count($this->orderIds) - $index <= count($this->best)) {
            return;
        }

        $id = $this->orderIds[$index];
        foreach ($this->destinations($id) as [$date, $slot]) {
            if ($this->fits($id, $date, $slot)) {
                $previous = $this->used[$date] ?? [];
                $this->place($id, $date, $slot);
                $this->search($index + 1);
                $this->used[$date] = $previous;
                unset($this->assignments[$id]);
            }
            if ($this->limited || count($this->best) === $this->target) {
                return;
            }
        }

        $this->search($index + 1);
    }

    /** @return Generator<int, array{string, string}> */
    private function destinations(int $id): Generator
    {
        $options = $this->choices[$id];
        foreach ($options['preferred'] as $date) {
            yield [$date, $options['slot']];
        }

        foreach ($options['dates'] as $date => $windows) {
            $length = strlen($windows);
            for ($offset = 0; $offset < $length; $offset += Allocator::WINDOW_LENGTH) {
                yield [$date, rtrim(substr($windows, $offset, Allocator::WINDOW_LENGTH))];
            }
        }
    }

    private function fits(int $id, string $date, string $slot): bool
    {
        if (++$this->probes > self::PROBE_LIMIT) {
            $this->limited = true;
            return false;
        }

        $used = $this->used[$date] ?? [];
        if (($used['total'] ?? 0) >= $this->dayStops[$date]
            || ($used['slots'][$slot] ?? 0) >= $this->windowStops[$date][$slot]
        ) {
            return false;
        }

        $workload = $this->choices[$id]['workload'];
        if ($workload === null || $used === []) {
            return true;
        }

        $booked = $this->counts[$date] ?? [];
        $combined = [$date => [
            'load' => $used['load'] ?? $booked['load'] ?? [],
            'window_load' => [$slot => $used['window_load'][$slot] ?? $booked['window_load'][$slot] ?? []],
        ]];
        $day = ['date' => $date, 'slots' => [['id' => $slot]]];
        return $workload->filter([$day], $combined)[0]['slots'] !== [];
    }

    private function place(int $id, string $date, string $slot): void
    {
        $this->assignments[$id] = ['date' => $date, 'slot' => $slot];
        $used = &$this->used[$date];
        $used['total'] = ($used['total'] ?? 0) + 1;
        $used['slots'][$slot] = ($used['slots'][$slot] ?? 0) + 1;
        $workload = $this->choices[$id]['workload'];
        if ($workload !== null) {
            $booked = $this->counts[$date] ?? [];
            $used['load'] ??= $booked['load'] ?? [];
            $used['window_load'][$slot] ??= $booked['window_load'][$slot] ?? [];
            Workload::add($used['load'], $workload->demand->mass, $workload->demand->minutes, 0);
            Workload::add($used['window_load'][$slot], $workload->demand->mass, $workload->demand->minutes, 0);
        }
    }
}

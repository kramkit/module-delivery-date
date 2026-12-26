<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Preview;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Calendar\ServicePlan;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Workload;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class CalendarPreview
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Config $config,
        private readonly Capacity $capacity,
        private readonly Calendar $calendar,
        private readonly BookingImpact $impact,
        private readonly Stores $stores
    ) {
    }

    public function execute(
        string $scope,
        int $scopeId,
        int $storeId,
        array $fields,
        ?DateTimeImmutable $now = null,
        array $sample = []
    ): array {
        $ownerId = $this->config->owner($storeId);
        $ownerEditsApply = $ownerId === $storeId || isset($this->stores->options($scope, $scopeId)[$ownerId]);
        $values = $this->settings->resolve($scope, $ownerId, $ownerEditsApply ? $fields : []);
        if ($ownerId !== $storeId) {
            $memberValues = $this->settings->resolve($scope, $storeId, $fields, ['enabled']);
            $values['proposed']['enabled'] = $memberValues['proposed']['enabled'];
            $values['overrides'] = array_merge(array_diff($values['overrides'], ['enabled']), $memberValues['overrides']);
        }

        $enabled = $values['proposed']['enabled'];
        if ($enabled !== '0' && $enabled !== '1') {
            throw new LocalizedException(__('Select Yes or No for Enabled.'));
        }

        try {
            $proposed = Schedule::fromArray($values['proposed']);
        } catch (InvalidArgumentException $exception) {
            throw new LocalizedException($this->guidance($exception->getMessage()));
        }

        $timezone = $this->config->timezone($ownerId);
        $now = $now === null ? new DateTimeImmutable('now', $timezone) : $now->setTimezone($timezone);
        $today = $now->format('Y-m-d');
        $civilDate = new DateTimeImmutable($today, new DateTimeZone('UTC'));
        $scenario = null;
        if (($sample['service'] ?? '') === '1') {
            $rules = $this->settings->resolve($scope, $storeId, $fields, ['methods', ...ServicePlan::FIELDS]);
            $scenario = Scenario::create($proposed, $rules['proposed'], $sample);
            $values['overrides'] = array_merge($values['overrides'], $rules['overrides']);
        }
        $workload = $this->sample($ownerId, $values['proposed'], $sample, $scenario?->skus ?? []);
        $counts = $this->capacity->counts(
            $ownerId, $today, $civilDate->modify('+89 days')->format('Y-m-d'), null, $workload !== null
        );
        $bookedCounts = $counts;
        if ($this->config->holdMinutes($storeId) > 0) {
            $counts = $this->capacity->withHolds(
                $counts, $ownerId, $today, $civilDate->modify('+89 days')->format('Y-m-d'), $workload !== null
            );
        }
        $options = $this->calendar->days($scenario?->schedule ?? $proposed, $now, $counts);
        if ($workload) {
            $options = $workload->filter($options, $counts);
        }
        $days = [];
        foreach ($options as $day) {
            $count = $counts[$day['date']] ?? ['total' => 0, 'slots' => []];
            $booked = $bookedCounts[$day['date']] ?? ['total' => 0, 'slots' => []];
            $remaining = $this->remaining($proposed->onDate($day['date'])->dayLimit, $count['total']);
            $windows = [];
            foreach ($day['slots'] as $slot) {
                $windowRemaining = $this->remaining($slot['limit'], $count['slots'][$slot['id']] ?? 0);
                $effectiveRemaining = $this->windowRemaining($windowRemaining, $remaining);
                $windows[] = [
                    'id' => $slot['id'],
                    'remaining' => $effectiveRemaining === null ? null : (string)$effectiveRemaining,
                    'holds' => max(0, ($count['slots'][$slot['id']] ?? 0) - ($booked['slots'][$slot['id']] ?? 0)),
                ];
            }

            $days[] = [
                'date' => $day['date'],
                'reason' => match ($day['reason']) {
                    '' => 'available',
                    'full' => $remaining === 0 ? 'day_full' : 'windows_full',
                    default => $day['reason'],
                },
                'booked' => $booked['total'],
                'holds' => max(0, $count['total'] - $booked['total']),
                'remaining' => $remaining,
                'windows' => $windows,
                'special_date' => $proposed->hasSpecialDate($day['date']),
            ];
        }

        $impacts = null;
        try {
            $saved = Schedule::fromArray($values['saved']);
            $impacts = $this->impact->compare($saved, $proposed, $bookedCounts, $timezone);
        } catch (InvalidArgumentException) {
            // A corrected draft can still be previewed when the saved schedule is invalid.
        }

        return [
            'now' => $now->format('Y-m-d H:i'),
            'timezone' => $timezone->getName(),
            'enabled' => $enabled === '1',
            'owner' => $ownerId === $storeId ? null : $this->stores->name($ownerId),
            'owner_edits_apply' => $ownerEditsApply,
            'overrides' => $values['overrides'],
            'days' => $days,
            'impact' => $impacts,
            'load_unit' => $workload ? ($workload->policy->weightUnit() === 'lbs' ? 'lb' : 'kg') : null,
            'service' => $scenario?->summary,
            'sample_minutes' => $workload?->demand->minutes,
            'load_warnings' => $workload ? $this->impact->workload($workload->policy, $bookedCounts) : [],
        ];
    }

    private function sample(int $ownerId, array $settings, array $sample, array $skus): ?Workload
    {
        $limits = trim($settings['load_limits'] ?? '');
        if ($limits === '') {
            return null;
        }
        $weight = $sample['weight'] ?? '';
        $minutes = $sample['minutes'] ?? '';
        if (!is_string($weight) || !is_string($minutes) || strlen($weight) > 32 || strlen($minutes) > 32) {
            throw new LocalizedException(__('Check the sample weight and handling minutes.'));
        }
        try {
            $unit = $this->config->unit($ownerId);
            $policy = new Policy($limits, trim($settings['handling_times'] ?? ''), $unit);
            return (new Workload($policy, $unit))->example(
                trim($weight) === '' ? '0' : trim($weight), $skus, trim($minutes) === '' ? null : trim($minutes)
            );
        } catch (InvalidArgumentException $error) {
            throw new LocalizedException(__('Check the delivery capacity rules and sample. %1', $error->getMessage()), $error);
        }
    }

    private function remaining(int $capacity, int $used): ?int
    {
        return $capacity === 0 ? null : max(0, $capacity - $used);
    }

    private function windowRemaining(?int $window, ?int $day): ?int
    {
        if ($window === null || $day === null) {
            return $window ?? $day;
        }

        return min($window, $day);
    }

    private function guidance(string $message): Phrase
    {
        return match (true) {
            str_contains($message, 'weekday_limits') => __('Use one line per weekday with a number from 1 to 7 and a stop limit from 0 to 100000.'),
            str_starts_with($message, 'special_dates') => __('Check Special Dates. Use distinct dates, valid daily limits, and non-overlapping delivery windows.'),
            str_contains($message, 'blackout') => __('Check blackout dates. Use YYYY-MM-DD for one-time closures or MM-DD for yearly closures.'),
            str_contains($message, 'lead_days') => __('Enter a lead time from 0 to 90 working days.'),
            str_contains($message, 'horizon') => __('Enter a booking horizon from 1 to 90 calendar days.'),
            str_contains($message, 'cutoff') => __('Enter the cutoff as a 24-hour time in HH:MM format.'),
            str_contains($message, 'day_limit') => __('Enter a daily capacity from 0 to 100000 orders.'),
            str_contains($message, 'Slot weekdays') => __('Choose at least one weekday for each delivery window.'),
            str_starts_with($message, 'weekdays') => __('Select at least one delivery weekday.'),
            str_contains($message, 'overlap') => __('Change the times or weekdays of overlapping delivery windows.'),
            default => __('Check the delivery window start, end, and order limit.'),
        };
    }
}

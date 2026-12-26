<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Preview;

use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Calendar\ServicePlan;
use Magento\Framework\Exception\LocalizedException;

final readonly class Scenario
{
    /** @param list<string> $skus */
    private function __construct(
        public Schedule $schedule,
        public array $skus,
        public array $summary
    ) {
    }

    /** The sample is confined to the permission-protected Admin preview. */
    public static function create(Schedule $base, array $settings, array $sample): self
    {
        foreach (['method', 'country', 'postcode', 'group', 'skus'] as $field) {
            if (!is_string($sample[$field] ?? '') || strlen($sample[$field] ?? '') > 8192) {
                throw new LocalizedException(__('Check the sample delivery details.'));
            }
        }
        $method = trim($sample['method'] ?? '');
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*_[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $method) || strlen($method) > 255) {
            throw new LocalizedException(__('Enter a sample shipping method such as flatrate_flatrate.'));
        }
        $methods = trim($settings['methods'] ?? '');
        if ($methods !== '' && !in_array($method, array_map('trim', explode(',', $methods)), true)) {
            throw new LocalizedException(__('The sample method is outside Shipping Methods for this store view.'));
        }
        $country = strtoupper(trim($sample['country'] ?? ''));
        $postcode = trim($sample['postcode'] ?? '');
        if (($country !== '' && !preg_match('/^[A-Z]{2}$/D', $country))
            || ($postcode !== '' && ($country === '' || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .-]{0,23}$/uD', $postcode)))
        ) {
            throw new LocalizedException(__('Use a two-letter country code and a valid sample postcode.'));
        }
        $group = $sample['group'] ?? '0';
        if (!preg_match('/^(0|[1-9][0-9]{0,9})$/D', $group) || (int)$group > 4294967295) {
            throw new LocalizedException(__('Choose a customer group for this sample.'));
        }
        $skus = preg_split('/\R/u', $sample['skus'] ?? '');
        if ($skus === false || count($skus) > 100) {
            throw new LocalizedException(__('Use up to 100 sample SKU lines.'));
        }
        $skus = array_values(array_filter(array_map('trim', $skus), static fn ($sku) => $sku !== ''));
        foreach ($skus as $sku) {
            if (mb_strlen($sku) > 64 || preg_match('/[\x00-\x1F\x7F]/', $sku)) {
                throw new LocalizedException(__('Use one SKU of up to 64 characters per line.'));
            }
        }
        try {
            $schedule = ServicePlan::resolve($base, $settings, $method, $country, $postcode, $skus, (int)$group);
        } catch (InvalidArgumentException $error) {
            throw new LocalizedException(__('Review your service rules. %1', $error->getMessage()), $error);
        }
        $conflict = ServicePlan::incompatible($schedule);
        return new self($schedule, $skus, [
            'lead' => $schedule->leadDays,
            'cutoff' => $schedule->cutoff === null ? null
                : sprintf('%02d:%02d', intdiv($schedule->cutoff, 60), $schedule->cutoff % 60),
            'weekdays' => $conflict ? [] : $schedule->deliveryDays,
            'starts' => $conflict ? [] : $schedule->windowStarts,
            'conflict' => $conflict,
            'destination_incomplete' => $country === '' || $postcode === '',
        ]);
    }
}

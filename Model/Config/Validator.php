<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Config;

use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use Magento\Framework\Exception\LocalizedException;

class Validator
{
    private const SCHEDULE_FIELDS = ['weekdays', 'blackouts', 'slots', 'lead_days', 'horizon', 'cutoff', 'day_limit', 'special_dates', 'weekday_limits'];

    public function validate(array $values): void
    {
        foreach (['enabled', 'required', 'allow_note'] as $field) {
            if (!in_array($values[$field], ['0', '1'], true)) {
                throw new LocalizedException(__('Delivery date Yes/No settings must be either Yes or No.'));
            }
        }
        if ($values['methods'] !== '') {
            foreach (explode(',', $values['methods']) as $method) {
                if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*_[A-Za-z0-9][A-Za-z0-9_.-]*$/D', trim($method))) {
                    throw new LocalizedException(__('Enter shipping methods as comma-separated carrier_method codes.'));
                }
            }
        }
        try {
            Schedule::fromArray(array_intersect_key($values, array_flip(self::SCHEDULE_FIELDS)));
        } catch (InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            $guidance = match (true) {
                str_contains($message, 'weekday_limits') => __('Use one line per weekday with a number from 1 to 7 and a stop limit from 0 to 100000.'),
                str_starts_with($message, 'special_dates') => __('Check Special Dates. Use distinct dates, valid daily limits, and non-overlapping delivery windows.'),
                str_contains($message, 'blackout') => __('Check blackout dates and ranges. Use YYYY-MM-DD for one-time closures or MM-DD for yearly closures.'),
                str_contains($message, 'Slot weekdays') => __('Check delivery window weekdays. Use distinct ISO weekday numbers from 1 to 7.'),
                str_contains($message, 'weekday') && !str_contains($message, 'overlap') => __('Select at least one distinct delivery weekday.'),
                str_contains($message, 'lead_days') => __('Enter a lead time from 0 to 90 working days.'),
                str_contains($message, 'horizon') => __('Enter a booking horizon from 1 to 90 calendar days.'),
                str_contains($message, 'cutoff') => __('Enter the cutoff as a valid 24-hour time in HH:MM format.'),
                str_contains($message, 'day_limit') => __('Enter a daily capacity from 0 to 100000.'),
                default => __('Check delivery windows for valid times, capacities, weekdays, and overlaps.'),
            };
            throw new LocalizedException($guidance);
        }
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Adapter;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Phrase;

class Choice
{
    public function __construct(private readonly ResolverInterface $locale)
    {
    }

    public static function value(string $date, string $slot): string
    {
        return $date === '' ? '' : $date . '|' . $slot;
    }

    /** @return array{string,string} */
    public static function split(string $value): array
    {
        if ($value === '') {
            return ['', ''];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}\|(?:\d{2}:\d{2}-\d{2}:\d{2})?$/D', $value)) {
            throw new LocalizedException(__('Choose a date and time from the available delivery options.'));
        }
        return explode('|', $value, 2);
    }

    public static function title(array $labels): Phrase
    {
        foreach (array_keys($labels) as $choice) {
            if (!str_ends_with($choice, '|')) {
                return __('Delivery date and time');
            }
        }
        return __('Delivery date');
    }

    /** @return array<string,string> */
    public function labels(array $days): array
    {
        // A civil date and a wall-clock time do not need a conversion to the browser's time zone.
        $zone = new DateTimeZone('UTC');
        $locale = $this->locale->getLocale();
        $dateFormat = new IntlDateFormatter($locale, IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, $zone);
        $timeFormat = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::SHORT, $zone);
        $labels = [];
        foreach ($days as $day) {
            if ($day['slots'] === []) {
                continue;
            }
            $date = $day['date'];
            $label = $dateFormat->format(new DateTimeImmutable($date, $zone)) ?: $date;
            foreach ($day['slots'] as ['id' => $slot]) {
                if ($slot === '') {
                    $labels[self::value($date, $slot)] = $label;
                    continue;
                }
                [$start, $end] = explode('-', $slot, 2);
                $from = $timeFormat->format(new DateTimeImmutable('1970-01-01 ' . $start, $zone)) ?: $start;
                $to = $timeFormat->format(new DateTimeImmutable('1970-01-01 ' . $end, $zone)) ?: $end;
                $labels[self::value($date, $slot)] = (string)__('%1, %2 to %3', $label, $from, $to);
            }
        }
        return $labels;
    }
}

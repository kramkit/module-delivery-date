<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

use InvalidArgumentException;

/**
 * @phpstan-type ServiceRule array{lead: int, days: list<int>, starts: list<string>, cutoff: ?int}
 */
final readonly class ServiceRules
{
    private const MAX_BYTES = 65535;
    private const MAX_RULES = 500;
    private const MAX_GROUP_ID = 4294967295;
    private const TIME_PATTERN = '/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/';

    /** @var array<int|string, ServiceRule> */
    private array $groupRules;

    /** @var array<int|string, ServiceRule> */
    private array $exactItemRules;

    /** @var array<string, ServiceRule> */
    private array $prefixItemRules;

    public function __construct(string $groupRules, string $itemRules)
    {
        $this->groupRules = self::parse($groupRules, 'Customer group schedules', true);
        $items = self::parse($itemRules, 'Item schedules', false);
        $exact = $prefixes = [];
        foreach ($items as $selector => $rule) {
            if ($selector !== '*' && str_ends_with((string) $selector, '*')) {
                $prefixes[$selector] = $rule;
            } else {
                $exact[$selector] = $rule;
            }
        }
        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->exactItemRules = $exact;
        $this->prefixItemRules = $prefixes;
    }

    /** @param list<string> $physicalSkus */
    public function apply(Schedule $base, int $groupId, array $physicalSkus): Schedule
    {
        $rules = [];
        $group = $this->groupRules[$groupId] ?? $this->groupRules['*'] ?? null;
        if ($group !== null) {
            $rules[] = $group;
        }
        foreach ($physicalSkus as $sku) {
            $rule = $this->itemRule($sku);
            if ($rule !== null) {
                $rules[] = $rule;
            }
        }
        if ($rules === []) {
            return $base;
        }

        $lead = $base->leadDays;
        $days = $base->deliveryDays;
        $starts = $base->windowStarts;
        $cutoff = $base->cutoff;
        foreach ($rules as $rule) {
            $lead = max($lead, $rule['lead']);
            $days = self::intersect($days, $rule['days'], 0);
            $starts = self::intersect($starts, $rule['starts'], '!');
            if ($rule['cutoff'] !== null) {
                $cutoff = min($cutoff ?? $rule['cutoff'], $rule['cutoff']);
            }
        }

        return $base->restrict($lead, $days, $starts, $cutoff);
    }

    /** @return ServiceRule|null */
    private function itemRule(string $sku): ?array
    {
        if (isset($this->exactItemRules[$sku])) {
            return $this->exactItemRules[$sku];
        }
        foreach ($this->prefixItemRules as $selector => $rule) {
            if (str_starts_with($sku, substr($selector, 0, -1))) {
                return $rule;
            }
        }

        return $this->exactItemRules['*'] ?? null;
    }

    private static function intersect(array $current, array $required, int|string $impossible): array
    {
        if ($current === [] || $required === []) {
            return $current === [] ? $required : $current;
        }

        // Schedule treats an empty restriction as unrestricted.
        return array_values(array_intersect($current, $required)) ?: [$impossible];
    }

    /** @return array<int|string, ServiceRule> */
    private static function parse(string $source, string $field, bool $groups): array
    {
        if (strlen($source) > self::MAX_BYTES || preg_match('//u', $source) !== 1) {
            throw new InvalidArgumentException(
                sprintf('%s requires valid UTF-8 text up to %d bytes.', $field, self::MAX_BYTES)
            );
        }

        $rules = [];
        foreach (preg_split('/\r\n|\r|\n/', $source) as $index => $line) {
            if (trim($line, " \t") === '') {
                continue;
            }

            try {
                if (count($rules) >= self::MAX_RULES) {
                    throw new InvalidArgumentException(sprintf('Enter at most %d rules.', self::MAX_RULES));
                }

                $parts = array_map(static fn (string $part): string => trim($part, " \t"), explode('|', $line));
                if (count($parts) < 2 || count($parts) > 5) {
                    throw new InvalidArgumentException('Use selector|lead_days|weekdays|window_starts|cutoff.');
                }

                [$selector, $lead, $weekdays, $starts, $cutoff] = array_pad($parts, 5, '*');
                self::validateSelector($selector, $groups);
                if (isset($rules[$selector])) {
                    throw new InvalidArgumentException('Each selector may appear only once.');
                }
                if (preg_match('/\A(?:0|[1-9][0-9]?)\z/', $lead) !== 1 || (int) $lead > 90) {
                    throw new InvalidArgumentException('Enter a lead time from 0 to 90 working days.');
                }

                $rules[$selector] = [
                    'lead' => (int) $lead,
                    'days' => array_map('intval', self::parseList($weekdays, '/\A[1-7]\z/', 'weekdays from 1 to 7')),
                    'starts' => self::parseList($starts, self::TIME_PATTERN, 'window starts in 24-hour HH:MM format'),
                    'cutoff' => self::parseCutoff($cutoff),
                ];
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException(
                    sprintf('%s line %d. %s', $field, $index + 1, $exception->getMessage()),
                    0,
                    $exception
                );
            }
        }

        return $rules;
    }

    private static function validateSelector(string $selector, bool $groups): void
    {
        if ($selector === '*') {
            return;
        }
        if ($groups) {
            if (preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $selector) !== 1
                || (int) $selector > self::MAX_GROUP_ID
            ) {
                throw new InvalidArgumentException('Use a customer group ID without leading zeros or *.');
            }
        } elseif (preg_match('/\A[^*|\p{Cc}\p{Zl}\p{Zp}]{1,64}\*?\z/u', $selector) !== 1) {
            throw new InvalidArgumentException(
                'Use an exact SKU or a SKU prefix followed by * (up to 64 SKU characters).'
            );
        }
    }

    /** @return list<string> */
    private static function parseList(string $source, string $pattern, string $label): array
    {
        if ($source === '*') {
            return [];
        }

        $entries = [];
        foreach (explode(',', $source) as $entry) {
            $entry = trim($entry, " \t");
            if (preg_match($pattern, $entry) !== 1 || isset($entries[$entry])) {
                throw new InvalidArgumentException(sprintf('List distinct %s, or use *.', $label));
            }
            $entries[$entry] = $entry;
        }

        return array_values($entries);
    }

    private static function parseCutoff(string $value): ?int
    {
        if ($value === '*') {
            return null;
        }
        if (preg_match(self::TIME_PATTERN, $value, $parts) !== 1) {
            throw new InvalidArgumentException('Enter a cutoff in 24-hour HH:MM format, or use *.');
        }

        return (int) $parts[1] * 60 + (int) $parts[2];
    }
}

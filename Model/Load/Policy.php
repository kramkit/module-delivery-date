<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Load;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class Policy
{
    private const UNLIMITED = ['mass' => null, 'minutes' => null];

    /** @var array<string, array<int, array{mass: ?int, minutes: ?int}>> */
    private array $limits = [];
    private int $baseMinutes = 0;
    /** @var array<string, int> */
    private array $exactMinutes = [];
    /** @var array<string, int> */
    private array $prefixMinutes = [];
    private readonly string $weightUnit;

    public function __construct(string $limits, string $times, string $weightUnit = 'kgs')
    {
        $this->weightUnit = FixedDecimal::weightUnit($weightUnit);
        foreach (self::lines($limits) as $line => $fields) {
            try {
                $this->addLimit($fields);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException(
                    sprintf('Invalid vehicle and service limits at line %d. %s', $line, $exception->getMessage()),
                    0,
                    $exception
                );
            }
        }
        foreach (self::lines($times) as $line => $fields) {
            try {
                $this->addMinutes($fields);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException(
                    sprintf('Invalid handling minutes at line %d. %s', $line, $exception->getMessage()),
                    0,
                    $exception
                );
            }
        }
        $this->baseMinutes = $this->exactMinutes['*'] ?? 0;
        unset($this->exactMinutes['*']);
    }

    /** @return array{mass: ?int, minutes: ?int} */
    public function dayLimits(string $date): array
    {
        return $this->dayLimitsForWeekday(self::weekday($date));
    }

    /** @return array{mass: ?int, minutes: ?int} */
    public function dayLimitsForWeekday(int $weekday): array
    {
        return $this->limits['day'][$weekday] ?? $this->limits['day'][0] ?? self::UNLIMITED;
    }

    /** @return array{mass: ?int, minutes: ?int} */
    public function windowLimits(string $date, string $slot): array
    {
        return $slot === '' ? self::UNLIMITED : $this->windowLimitsForWeekday(self::weekday($date), $slot);
    }

    /** @return array{mass: ?int, minutes: ?int} */
    public function windowLimitsForWeekday(int $weekday, string $slot): array
    {
        if ($slot === '') {
            return self::UNLIMITED;
        }
        return $this->limits[$slot][$weekday] ?? $this->limits[$slot][0]
            ?? $this->limits['*'][$weekday] ?? $this->limits['*'][0] ?? self::UNLIMITED;
    }

    public function hasLimits(): bool
    {
        foreach ($this->limits as $weekdays) {
            foreach ($weekdays as $limit) {
                if ($limit !== self::UNLIMITED) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param array{mass: ?int, minutes: ?int} $limits */
    public static function fits(array $limits, Demand $requested, Demand $used): bool
    {
        return ($limits['mass'] === null || $requested->mass <= $limits['mass'] - $used->mass)
            && ($limits['minutes'] === null || $requested->minutes <= $limits['minutes'] - $used->minutes);
    }

    public function baseMinutes(): int
    {
        return $this->baseMinutes;
    }

    public function perUnitMinutes(string $sku): int
    {
        if (isset($this->exactMinutes[$sku])) {
            return $this->exactMinutes[$sku];
        }
        $length = 0;
        $minutes = 0;
        foreach ($this->prefixMinutes as $prefix => $ruleMinutes) {
            $prefix = (string)$prefix;
            if (strlen($prefix) > $length && str_starts_with($sku, $prefix)) {
                $length = strlen($prefix);
                $minutes = $ruleMinutes;
            }
        }
        return $minutes;
    }

    public function formatMass(int $mass): string
    {
        return FixedDecimal::formatMass($mass, $this->weightUnit);
    }

    public function weightUnit(): string
    {
        return $this->weightUnit;
    }

    /** @param list<string> $fields */
    private function addLimit(array $fields): void
    {
        [$selector, $mass, $minutes, $weekdays] = $fields + ['', '', '', ''];
        if (count($fields) < 3 || count($fields) > 4 || !self::validSelector($selector)) {
            throw new InvalidArgumentException('Use day, *, or an HH:MM-HH:MM window, followed by mass and minutes.');
        }
        if ($mass !== '' && preg_match('/\A[0-9]+(?:\.[0-9]{1,4})?\z/', $mass) !== 1) {
            throw new InvalidArgumentException('Use a non-negative mass with up to four decimal places.');
        }
        $mass = $mass === '' ? 0 : FixedDecimal::units($mass);
        $minutes = $minutes === '' ? 0 : FixedDecimal::integer($minutes);
        $limit = [
            'mass' => $mass === 0 ? null : FixedDecimal::kilograms([$mass, 0], $this->weightUnit),
            'minutes' => $minutes === 0 ? null : $minutes,
        ];

        foreach (self::limitWeekdays($weekdays) as $day) {
            if (isset($this->limits[$selector][$day])) {
                throw new InvalidArgumentException('The selector already has limits for this weekday.');
            }
            $this->limits[$selector][$day] = $limit;
        }
    }

    /** @param list<string> $fields */
    private function addMinutes(array $fields): void
    {
        if (count($fields) !== 2 || preg_match('/\A(?:\*|[^*|\x00-\x1f\x7f]{1,255}\*?)\z/u', $fields[0]) !== 1) {
            throw new InvalidArgumentException('Use *, an exact SKU, or a SKU prefix ending in *, followed by minutes.');
        }
        [$selector, $value] = $fields;
        $minutes = FixedDecimal::integer($value);
        if ($selector !== '*' && str_ends_with($selector, '*')) {
            $key = substr($selector, 0, -1);
            if (isset($this->prefixMinutes[$key])) {
                throw new InvalidArgumentException('The SKU prefix already has a handling time.');
            }
            $this->prefixMinutes[$key] = $minutes;
            return;
        }
        if (isset($this->exactMinutes[$selector])) {
            throw new InvalidArgumentException('The selector already has a handling time.');
        }
        $this->exactMinutes[$selector] = $minutes;
    }

    private static function validSelector(string $selector): bool
    {
        if ($selector === 'day' || $selector === '*') {
            return true;
        }
        return preg_match('/\A((?:[01][0-9]|2[0-3]):[0-5][0-9])-((?:[01][0-9]|2[0-3]):[0-5][0-9])\z/', $selector, $times)
            && $times[1] < $times[2];
    }

    public static function weekday(string $date): int
    {
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1 || str_starts_with($date, '0000')) {
            throw new InvalidArgumentException('Use a valid delivery date in YYYY-MM-DD format.');
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Use a valid delivery date in YYYY-MM-DD format.');
        }
        return (int)$day->format('N');
    }

    /** @return list<int> */
    private static function limitWeekdays(string $weekdays): array
    {
        if ($weekdays === '' || $weekdays === '*') {
            return [0];
        }
        $days = [];
        foreach (explode(',', $weekdays) as $day) {
            $day = trim($day, " \t");
            if (preg_match('/\A[1-7]\z/', $day) !== 1) {
                throw new InvalidArgumentException('Use ISO weekdays from 1 to 7.');
            }
            $days[] = (int)$day;
        }
        return $days;
    }

    /** @return iterable<int, list<string>> */
    private static function lines(string $value): iterable
    {
        $lines = preg_split('/\R/u', $value);
        if ($lines === false || count($lines) > 500) {
            throw new InvalidArgumentException('Use valid UTF-8 and up to 500 lines per workload rule list.');
        }
        foreach ($lines as $number => $line) {
            if (trim($line, " \t") !== '') {
                yield $number + 1 => array_map(static fn (string $field): string => trim($field, " \t"), explode('|', $line));
            }
        }
    }
}

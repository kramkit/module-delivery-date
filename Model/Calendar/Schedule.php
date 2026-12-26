<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class Schedule
{
    /**
     * @param list<int> $weekdays
     * @param list<array{start: string, end: string}> $blackouts
     * @param list<array{id: string, start: int, end: int, limit: int, weekdays: list<int>}> $slots
     * @param array<string, array{weekday: int, limit: ?int, slots: ?array}> $specialDates
     * @param array<int, int> $weekdayLimits
     */
    private function __construct(
        public array $weekdays,
        private array $blackouts,
        public array $slots,
        public int $leadDays,
        public int $horizon,
        public ?int $cutoff,
        public int $dayLimit,
        public array $deliveryDays = [],
        public array $windowStarts = [],
        private array $specialDates = [],
        private array $weekdayLimits = []
    ) {
    }

    public static function fromArray(array $settings): self
    {
        $weekdays = self::parseWeekdays(self::text($settings, 'weekdays'), 'weekdays');
        $cutoff = self::text($settings, 'cutoff');
        $slots = self::parseSlots(self::text($settings, 'slots'), $weekdays);

        return new self(
            $weekdays,
            self::parseBlackouts(self::text($settings, 'blackouts')),
            $slots,
            self::integer($settings['lead_days'] ?? null, 0, 90, 'lead_days'),
            self::integer($settings['horizon'] ?? null, 1, 90, 'horizon'),
            $cutoff === '' ? null : self::time($cutoff, 'cutoff'),
            self::integer($settings['day_limit'] ?? null, 0, 100000, 'day_limit'),
            specialDates: self::parseSpecialDates(($settings + ['special_dates' => ''])['special_dates'], $slots),
            weekdayLimits: self::parseWeekdayLimits(($settings + ['weekday_limits' => ''])['weekday_limits'])
        );
    }

    public function restrict(int $lead, array $days = [], array $starts = [], ?int $cutoff = null): self
    {
        return new self(
            $this->weekdays, $this->blackouts, $this->slots, max($this->leadDays, $lead), $this->horizon,
            $cutoff === null ? $this->cutoff : min($this->cutoff ?? $cutoff, $cutoff),
            $this->dayLimit, $days, $starts, $this->specialDates, $this->weekdayLimits
        );
    }

    public function onDate(string $date, ?int $weekday = null): self
    {
        $entry = $this->specialDates[$date] ?? null;
        $dayLimit = $this->dayLimit;
        if ($this->weekdayLimits !== []) {
            $weekday ??= $entry['weekday'] ?? (int)(new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('N');
            $dayLimit = $this->weekdayLimits[$weekday] ?? $dayLimit;
        }

        if ($entry === null && $dayLimit === $this->dayLimit) {
            return $this;
        }

        return new self(
            $entry === null ? $this->weekdays : [$entry['weekday']],
            $this->blackouts,
            $entry['slots'] ?? $this->slots,
            $this->leadDays,
            $this->horizon,
            $this->cutoff,
            $entry['limit'] ?? $dayLimit,
            $this->deliveryDays,
            $this->windowStarts
        );
    }

    public function hasSpecialDate(string $date): bool
    {
        return isset($this->specialDates[$date]);
    }

    public function hasLimits(): bool
    {
        if ($this->dayLimit > 0 || self::hasWindowLimits($this->slots)) {
            return true;
        }
        foreach ($this->weekdayLimits as $limit) {
            if ($limit > 0) {
                return true;
            }
        }
        foreach ($this->specialDates as $entry) {
            if (($entry['limit'] ?? 0) > 0 || self::hasWindowLimits($entry['slots'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    private static function hasWindowLimits(array $slots): bool
    {
        foreach ($slots as $slot) {
            if ($slot['limit'] > 0) {
                return true;
            }
        }

        return false;
    }

    public function isBlackout(string $date): bool
    {
        $monthDay = substr($date, 5);
        foreach ($this->blackouts as $blackout) {
            $start = $blackout['start'];
            $end = $blackout['end'];
            $day = strlen($start) === 5 ? $monthDay : $date;
            $matches = $start <= $end ? $day >= $start && $day <= $end : $day >= $start || $day <= $end;
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    private static function text(array $settings, string $field): string
    {
        $value = $settings[$field] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('%s must be text.', $field));
        }

        return trim($value, " \t\r\n");
    }

    private static function integer(mixed $value, int $min, int $max, string $field): int
    {
        if (is_string($value) && preg_match('/\A[0-9]+\z/', $value) === 1) {
            $digits = ltrim($value, '0') ?: '0';
            $number = (int) $digits;
            if ((string) $number === $digits) {
                $value = $number;
            }
        }

        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException(sprintf('%s must be an integer from %d to %d.', $field, $min, $max));
        }

        return $value;
    }

    /** @return list<int> */
    private static function parseWeekdays(string $value, string $field): array
    {
        $weekdays = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part, " \t");
            if (preg_match('/\A[1-7]\z/', $part) !== 1 || in_array((int) $part, $weekdays, true)) {
                throw new InvalidArgumentException(sprintf('%s must list distinct ISO weekdays from 1 to 7.', $field));
            }
            $weekdays[] = (int) $part;
        }

        return $weekdays;
    }

    /** @return array<int, int> */
    private static function parseWeekdayLimits(mixed $value): array
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('weekday_limits must be text.');
        }

        $limits = [];
        foreach (preg_split('/\r\n|\r|\n/', $value) as $index => $line) {
            if (trim($line, " \t") === '') {
                continue;
            }

            $field = sprintf('weekday_limits line %d', $index + 1);
            $parts = array_map(static fn (string $part): string => trim($part, " \t"), explode('|', $line));
            if (count($parts) !== 2 || preg_match('/\A[1-7]\z/', $parts[0]) !== 1) {
                throw new InvalidArgumentException(sprintf('%s must use ISO weekday|limit.', $field));
            }

            [$weekday, $limit] = $parts;
            if (isset($limits[$weekday])) {
                throw new InvalidArgumentException(sprintf('%s repeats ISO weekday %s.', $field, $weekday));
            }
            $limits[(int) $weekday] = self::integer($limit, 0, 100000, $field . ' limit');
        }

        return $limits;
    }

    /** @return list<array{start: string, end: string}> */
    private static function parseBlackouts(string $value): array
    {
        $blackouts = [];
        foreach (preg_split('/\r\n|\r|\n/', $value) as $line) {
            if (trim($line, " \t") === '') {
                continue;
            }

            foreach (explode(',', $line) as $entry) {
                $parts = array_map(static fn (string $part): string => trim($part, " \t"), explode('..', $entry));
                $start = $parts[0];
                $end = $parts[1] ?? $start;
                $fixed = self::isDate($start) && self::isDate($end) && $start <= $end;
                $annual = self::isDate('2000-' . $start) && self::isDate('2000-' . $end);
                if (count($parts) > 2 || (!$fixed && !$annual)) {
                    throw new InvalidArgumentException(sprintf('Invalid blackout date or range: %s.', trim($entry)));
                }

                $blackouts[] = ['start' => $start, 'end' => $end];
            }
        }

        return $blackouts;
    }

    private static function isDate(string $date): bool
    {
        return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /** @return array<string, array{weekday: int, limit: ?int, slots: ?array}> */
    private static function parseSpecialDates(mixed $source, array $weeklySlots): array
    {
        if (!is_string($source) || strlen($source) > 65535) {
            throw new InvalidArgumentException('special_dates must be text of at most 65535 bytes.');
        }

        $dates = $validatedWeekdays = [];
        $utc = new DateTimeZone('UTC');
        foreach (preg_split('/\r\n|\r|\n/', $source) as $index => $line) {
            if (trim($line, " \t") === '') {
                continue;
            }

            try {
                $parts = array_map(static fn (string $part): string => trim($part, " \t"), explode('|', $line));
                if (count($parts) !== 3 || !self::isDate($parts[0]) || isset($dates[$parts[0]])) {
                    throw new InvalidArgumentException('Enter one distinct YYYY-MM-DD date per row.');
                }

                [$date, $limit, $windows] = $parts;
                $weekday = (int)(new DateTimeImmutable($date, $utc))->format('N');
                $dailyLimit = $limit === '' ? null : self::integer($limit, 0, 100000, 'Daily capacity');
                $slots = match ($windows) {
                    'regular' => null,
                    'date-only' => [],
                    default => self::parseSpecialWindows($windows, $weekday),
                };
                if ($slots === null && !isset($validatedWeekdays[$weekday])) {
                    self::validateOverlaps($weeklySlots, [$weekday]);
                    $validatedWeekdays[$weekday] = true;
                }

                $dates[$date] = ['weekday' => $weekday, 'limit' => $dailyLimit, 'slots' => $slots];
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException(
                    sprintf('special_dates line %d: %s', $index + 1, $exception->getMessage()),
                    0,
                    $exception
                );
            }
        }

        return $dates;
    }

    private static function parseSpecialWindows(string $source, int $weekday): array
    {
        $windows = [];
        foreach (explode(',', $source) as $entry) {
            $parts = array_map(static fn (string $part): string => trim($part, " \t"), explode('@', $entry));
            if ($parts[0] === '' || count($parts) > 2) {
                throw new InvalidArgumentException('Enter one or more delivery windows.');
            }
            $limit = isset($parts[1]) ? self::integer($parts[1], 0, 100000, 'Window capacity') : 0;
            $windows[] = $parts[0] . '|' . $limit;
        }

        return self::parseSlots(implode("\n", $windows), [$weekday]);
    }

    /**
     * @param list<int> $workingWeekdays
     * @return list<array{id: string, start: int, end: int, limit: int, weekdays: list<int>}>
     */
    private static function parseSlots(string $value, array $workingWeekdays): array
    {
        $slots = [];
        foreach (preg_split('/\r\n|\r|\n/', $value) as $line) {
            if (trim($line, " \t") === '') {
                continue;
            }

            $parts = array_map(static fn (string $part): string => trim($part, " \t"), explode('|', $line));
            [$window, $limit, $weekdays] = $parts + ['', '', ''];
            if (count($parts) > 3
                || preg_match('/\A([0-9]{2}:[0-9]{2})-([0-9]{2}:[0-9]{2})\z/', $window, $times) !== 1
            ) {
                throw new InvalidArgumentException(sprintf('Invalid delivery window: %s.', $line));
            }

            $start = self::time($times[1], 'Window start');
            $end = self::time($times[2], 'Window end');
            if ($start >= $end) {
                throw new InvalidArgumentException(sprintf('Window end must follow its start: %s.', $window));
            }

            $slots[] = [
                'id' => $window,
                'start' => $start,
                'end' => $end,
                'limit' => $limit === '' ? 0 : self::integer($limit, 0, PHP_INT_MAX, 'Slot capacity'),
                'weekdays' => $weekdays === '' ? $workingWeekdays : self::parseWeekdays($weekdays, 'Slot weekdays'),
            ];
        }

        usort($slots, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
        self::validateOverlaps($slots, $workingWeekdays);

        return $slots;
    }

    private static function validateOverlaps(array $slots, array $workingWeekdays): void
    {
        $endByWeekday = [];
        foreach ($slots as $slot) {
            foreach (array_intersect($slot['weekdays'], $workingWeekdays) as $day) {
                if ($slot['start'] < ($endByWeekday[$day] ?? 0)) {
                    throw new InvalidArgumentException(sprintf('Delivery windows overlap on ISO weekday %d.', $day));
                }
                $endByWeekday[$day] = $slot['end'];
            }
        }
    }

    private static function time(string $value, string $field): int
    {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/', $value, $parts) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must use the 24-hour HH:MM format.', $field));
        }

        return (int) $parts[1] * 60 + (int) $parts[2];
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

use InvalidArgumentException;

final class Rules
{
    private array $routes = [];
    private array $products = [];

    public function __construct(string $routes, string $products)
    {
        foreach ($this->lines($routes) as $line => $text) {
            $parts = array_map('trim', explode('|', $text));
            [$method, $country, $prefix, $lead, $days, $starts, $cutoff] = array_pad($parts, 7, '*');
            $country = strtoupper($country);
            $prefix = $this->postal($prefix);
            if (count($parts) < 4 || count($parts) > 7
                || !preg_match('/^(?:\*|[A-Za-z0-9][A-Za-z0-9_.-]*_[A-Za-z0-9][A-Za-z0-9_.-]*)$/D', $method)
                || !preg_match('/^(?:\*|[A-Z]{2})$/D', $country)
                || !preg_match('/^(?:\*|[A-Z0-9]{1,20})$/D', $prefix)
                || !$this->validLead($lead)
                || !preg_match('/^(?:\*|[1-7](?:,[1-7]){0,6})$/D', $days)
                || ($cutoff !== '*' && !$this->validTime($cutoff))
            ) {
                throw new InvalidArgumentException('Invalid delivery route at line ' . $line);
            }
            $starts = $starts === '*' ? [] : explode(',', $starts);
            foreach ($starts as $time) {
                if (!$this->validTime($time)) {
                    throw new InvalidArgumentException('Invalid window start at line ' . $line);
                }
            }
            $this->routes[] = [
                'method' => $method, 'country' => $country, 'prefix' => $prefix, 'lead' => (int)$lead,
                'days' => $days === '*' ? [] : array_map('intval', explode(',', $days)),
                'starts' => $starts,
                'cutoff' => $cutoff === '*' ? null : (int)substr($cutoff, 0, 2) * 60 + (int)substr($cutoff, 3),
            ];
        }
        foreach ($this->lines($products) as $line => $text) {
            $parts = array_map('trim', explode('|', $text));
            if (count($parts) !== 2 || !$this->validLead($parts[1])
                || !preg_match('/^[^*|\x00-\x1f]{1,255}\*?$/uD', $parts[0])
            ) {
                throw new InvalidArgumentException('Invalid SKU preparation rule at line ' . $line);
            }
            $this->products[] = [rtrim($parts[0], '*'), str_ends_with($parts[0], '*'), (int)$parts[1]];
        }
    }

    /** First matching delivery zone wins. Every physical SKU can independently extend preparation. */
    public function apply(Schedule $schedule, string $method, string $country, string $postcode, array $skus): Schedule
    {
        $lead = 0;
        foreach ($this->products as [$key, $isPrefix, $days]) {
            foreach ($skus as $sku) {
                if ($isPrefix ? str_starts_with($sku, $key) : $sku === $key) {
                    $lead = max($lead, $days);
                }
            }
        }
        $postcode = $this->postal($postcode);
        foreach ($this->routes as $route) {
            if (($route['method'] === '*' || $route['method'] === $method)
                && ($route['country'] === '*' || $route['country'] === strtoupper($country))
                && ($route['prefix'] === '*' || str_starts_with($postcode, $route['prefix']))
            ) {
                return $schedule->restrict(
                    max($lead, $route['lead']),
                    $route['days'],
                    $route['starts'],
                    $route['cutoff']
                );
            }
        }
        return $lead > 0 ? $schedule->restrict($lead) : $schedule;
    }

    private function lines(string $text): iterable
    {
        $lines = preg_split('/\R/u', $text);
        if ($lines === false || count($lines) > 500) {
            throw new InvalidArgumentException('Use up to 500 lines per rule list.');
        }
        foreach ($lines as $i => $line) {
            if (trim($line) !== '') {
                yield $i + 1 => trim($line);
            }
        }
    }

    private function validLead(string $value): bool
    {
        return preg_match('/^(0|[1-9]\d?)$/D', $value) === 1 && (int)$value <= 90;
    }

    private function validTime(string $value): bool
    {
        return preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value) === 1;
    }

    private function postal(string $value): string
    {
        return strtoupper(str_replace([' ', '-'], '', trim($value)));
    }
}

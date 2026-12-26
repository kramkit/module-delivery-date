<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Recovery;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Exception\LocalizedException;

final readonly class Request
{
    public const MAX_ORDERS = 25;

    private function __construct(
        public int $store,
        public string $date,
        public string $from,
        public string $through,
        public array $orders,
        public bool $preferSame
    ) {
    }

    public static function fromPost(array $post): self
    {
        $orders = $post['orders'] ?? [];
        if (!is_array($orders) || !array_is_list($orders) || !$orders || count($orders) > self::MAX_ORDERS) {
            throw new LocalizedException(__('Select between 1 and %1 orders.', self::MAX_ORDERS));
        }
        $orders = array_map(self::id(...), $orders);
        if (count(array_unique($orders)) !== count($orders)
            || !in_array($post['prefer_same'] ?? '0', ['0', '1'], true)
        ) {
            throw new LocalizedException(__('Reload the schedule and review your selection.'));
        }
        foreach (['date', 'from', 'through'] as $key) {
            $value = $post[$key] ?? null;
            if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            ) {
                throw new LocalizedException(__('Enter a valid delivery date.'));
            }
        }
        return new self(
            self::id($post['store'] ?? null), $post['date'], $post['from'], $post['through'],
            $orders, ($post['prefer_same'] ?? '0') === '1'
        );
    }

    public function validateRange(DateTimeImmutable $now): void
    {
        if ($this->date < $now->format('Y-m-d') || $this->from <= $this->date
            || $this->through < $this->from || $this->through > self::lastDay($now)
        ) {
            throw new LocalizedException(__('Choose later dates within the next 90 days, including today.'));
        }
    }

    public static function lastDay(DateTimeImmutable $now): string
    {
        $civil = new DateTimeImmutable($now->format('Y-m-d'), new DateTimeZone('UTC'));
        return $civil->modify('+89 days')->format('Y-m-d');
    }

    private static function id(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || (string)(int)$value !== (string)$value
            || (int)$value < 1 || (int)$value > 4294967295
        ) {
            throw new LocalizedException(__('Reload the schedule and review your selection.'));
        }
        return (int)$value;
    }
}

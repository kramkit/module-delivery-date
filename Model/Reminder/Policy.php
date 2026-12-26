<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Reminder;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\LocalDay;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Utilization;
use Magento\Sales\Model\Order;

class Policy
{
    public function __construct(private readonly Config $config, private readonly Utilization $utilization)
    {
    }

    public function enabled(int $store): bool
    {
        return $store > 0 && $this->config->enabled($store)
            && $this->config->operation($store, 'reminders') === '1';
    }

    /** The send date is a civil day in the order store, independent of the server and fleet owner. */
    public function dueDate(int $store, int $timestamp): ?string
    {
        if (!$this->enabled($store)) {
            return null;
        }
        $days = $this->config->operation($store, 'reminder_days');
        $time = $this->config->operation($store, 'reminder_time');
        if (!preg_match('/^[1-7]$/D', $days)
            || !preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', $time, $match)
        ) {
            return null;
        }
        $zone = $this->config->timezone($store);
        $now = (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
        $day = new DateTimeImmutable($now->format('Y-m-d'), new DateTimeZone('UTC'));
        $sendAt = (new LocalDay($day, $zone))->instant(60 * (int)$match[1] + (int)$match[2], true);
        return $sendAt !== null && $timestamp >= $sendAt ? $day->modify("+$days days")->format('Y-m-d') : null;
    }

    /** Use the dispatch timetable. A fully booked window still serves its existing orders. */
    public function windows(int $store, string $date): array
    {
        $day = $this->utilization->summarize(
            $this->config->schedule($store), $date, null, [], $this->config->timezone($store)
        );
        return array_keys($day['windows']);
    }

    public function start(array $row): ?int
    {
        $zone = $this->config->timezone((int)$row['store_id']);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $row['delivery_date'], new DateTimeZone('UTC'));
        if ($zone->getName() !== $row['timezone'] || !$date || $date->format('Y-m-d') !== $row['delivery_date']) {
            return null;
        }
        $day = new LocalDay($date, $zone);
        $slot = (string)$row['delivery_slot'];
        if ($slot === '') {
            return $day->exists() ? $day->instant(0, true) : null;
        }
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)-\d{2}:\d{2}$/D', $slot, $parts)) {
            return null;
        }
        return $day->instant((int)$parts[1] * 60 + (int)$parts[2]);
    }

    public function matches(array $row, ?array $order): bool
    {
        return $order && (int)$row['order_id'] === (int)$order['entity_id']
            && (int)$row['store_id'] === (int)$order['store_id']
            && (int)$row['revision'] === (int)$order['kramkit_delivery_revision']
            && $row['delivery_date'] === $order['kramkit_delivery_date']
            && (string)$row['delivery_slot'] === (string)$order['kramkit_delivery_slot']
            && $row['timezone'] === $order['kramkit_delivery_timezone'];
    }

    public function eligible(array $row, ?array $order, int $timestamp): bool
    {
        $store = (int)$row['store_id'];
        return $this->matches($row, $order) && $this->enabled($store)
            && in_array($order['state'], [Order::STATE_NEW, Order::STATE_PROCESSING], true)
            && $this->config->eligible($store, (string)$order['shipping_method'])
            && trim((string)$order['customer_email']) !== ''
            && ($this->start($row) ?? 0) > $timestamp;
    }
}

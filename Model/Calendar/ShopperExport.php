<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Sales\Model\Order;

class ShopperExport
{
    public function __construct(private readonly EncryptorInterface $encryptor)
    {
    }

    public function content(Order $order): ?string
    {
        $times = $this->eventTimes($order);
        if ($times === null) {
            return null;
        }

        $uid = $this->encryptor->hash('kramkit-delivery-calendar:' . (int)$order->getId());
        return implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//KramKit//Delivery Date//EN', 'CALSCALE:GREGORIAN',
            'BEGIN:VEVENT', 'UID:' . $uid, 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'SEQUENCE:' . max(0, (int)$order->getData('kramkit_delivery_revision')),
            ...$times, 'SUMMARY:Delivery', 'CLASS:PRIVATE', 'END:VEVENT', 'END:VCALENDAR', '',
        ]);
    }

    /** @return list<string>|null */
    public function eventTimes(Order $order): ?array
    {
        if (!$order->getId() || $order->getState() === Order::STATE_CANCELED) {
            return null;
        }

        $value = (string)$order->getData('kramkit_delivery_date');
        if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
        ) {
            return null;
        }

        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        $window = (string)$order->getData('kramkit_delivery_slot');
        if ($window === '') {
            $next = $date->modify('+1 day')->format('Ymd');
            return strlen($next) === 8 ? ['DTSTART;VALUE=DATE:' . $date->format('Ymd'), 'DTEND;VALUE=DATE:' . $next]
                : null;
        }

        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])-([01][0-9]|2[0-3]):([0-5][0-9])\z/', $window, $parts) !== 1) {
            return null;
        }
        try {
            $zone = new DateTimeZone((string)$order->getData('kramkit_delivery_timezone'));
        } catch (\Exception) {
            return null;
        }

        $day = new LocalDay($date, $zone);
        $start = $day->instant((int)$parts[1] * 60 + (int)$parts[2]);
        $end = $day->instant((int)$parts[3] * 60 + (int)$parts[4]);
        if ($start === null || $end === null || $end <= $start) {
            return null;
        }
        return ['DTSTART:' . gmdate('Ymd\THis\Z', $start), 'DTEND:' . gmdate('Ymd\THis\Z', $end)];
    }
}

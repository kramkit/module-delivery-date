<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Exception\LocalizedException;

/** Portable UTC windows and floating all-day dates avoid importing a store's clock as a viewer's clock. */
class Export
{
    public function content(array $orders, string $host): string
    {
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//KramKit//Delivery Date//EN', 'CALSCALE:GREGORIAN'];
        $utc = new DateTimeZone('UTC');
        $stamp = gmdate('Ymd\THis\Z');
        foreach ($orders as $order) {
            $date = new DateTimeImmutable($order['kramkit_delivery_date'], $utc);
            $window = (string)$order['kramkit_delivery_slot'];
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:delivery-' . (int)$order['entity_id'] . '@' . preg_replace('/[^a-z0-9.-]/i', '', $host);
            $lines[] = 'DTSTAMP:' . $stamp;
            $lines[] = 'SEQUENCE:' . (int)$order['kramkit_delivery_revision'];
            if ($window === '') {
                $lines[] = 'DTSTART;VALUE=DATE:' . $date->format('Ymd');
                $lines[] = 'DTEND;VALUE=DATE:' . $date->modify('+1 day')->format('Ymd');
            } else {
                $local = new LocalDay($date, new DateTimeZone($order['kramkit_delivery_timezone']));
                foreach (array_combine(['DTSTART', 'DTEND'], explode('-', $window)) as $key => $time) {
                    $instant = $local->instant((int)substr($time, 0, 2) * 60 + (int)substr($time, 3, 2));
                    if ($instant === null) {
                        throw new LocalizedException(__('Review the recorded delivery times before exporting.'));
                    }
                    $lines[] = $key . ':' . gmdate('Ymd\THis\Z', $instant);
                }
            }
            $number = str_replace(['\\', ';', ',', "\r", "\n"], ['\\\\', '\;', '\,', '', ''], $order['increment_id']);
            $lines[] = 'SUMMARY:Delivery ' . $number;
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        $output = '';
        foreach ($lines as $line) {
            while (strlen($line) > 75) {
                $part = mb_strcut($line, 0, 75, 'UTF-8');
                $output .= $part . "\r\n";
                $line = ' ' . substr($line, strlen($part));
            }
            $output .= $line . "\r\n";
        }
        return $output;
    }
}

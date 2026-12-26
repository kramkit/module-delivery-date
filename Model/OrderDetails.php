<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use Magento\Sales\Model\Order;

class OrderDetails
{
    /** @return list<array{label:\Magento\Framework\Phrase, value:string}> */
    public function rows(Order $order, bool $includeNote = true): array
    {
        if (!$order->getData('kramkit_delivery_date')) {
            return [];
        }
        $labels = [
            'kramkit_delivery_date' => __('Delivery Date'),
            'kramkit_delivery_slot' => __('Delivery Window'),
            'kramkit_delivery_timezone' => __('Time Zone'),
        ];
        if ($includeNote) {
            $labels['kramkit_delivery_note'] = __('Delivery Note');
        }
        $rows = [];
        foreach ($labels as $key => $label) {
            $value = (string)$order->getData($key);
            if ($value !== '') {
                $rows[] = ['label' => $label, 'value' => $value];
            }
        }
        return $rows;
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;

class PackingSheet
{
    /**
     * @return array{number:string,store:int,date:string,window:string,timezone:string,note:string,
     *     items:list<array{sku:string,name:string,quantity:string}>}
     */
    public function forOrder(Order $order): array
    {
        $date = (string)$order->getData('kramkit_delivery_date');
        if ($date === '' || $order->getIsVirtual() || $order->getState() === Order::STATE_CANCELED) {
            throw new LocalizedException(__('A packing sheet is only available for an active scheduled delivery.'));
        }

        $items = [];
        foreach ($order->getAllItems() as $item) {
            if ($item->getIsVirtual() || $item->getLockedDoShip()) {
                continue;
            }
            // Magento excludes dummy items and quantities already shipped, refunded or canceled.
            $quantity = (float)$item->getQtyToShip();
            if ($quantity <= 0) {
                continue;
            }
            $items[] = [
                'sku' => (string)$item->getSku(),
                'name' => (string)$item->getName(),
                'quantity' => rtrim(rtrim(number_format($quantity, 8, '.', ''), '0'), '.'),
            ];
        }

        return [
            'number' => (string)$order->getIncrementId(),
            'store' => (int)$order->getStoreId(),
            'date' => $date,
            'window' => (string)$order->getData('kramkit_delivery_slot'),
            'timezone' => (string)$order->getData('kramkit_delivery_timezone'),
            'note' => (string)$order->getData('kramkit_delivery_note'),
            'items' => $items,
        ];
    }
}

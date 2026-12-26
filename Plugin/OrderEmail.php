<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Plugin;

use KramKit\DeliveryDate\Model\OrderDetails;
use Magento\Framework\Escaper;
use Magento\Sales\Block\Order\Email\Items;
use Magento\Sales\Model\Order;

class OrderEmail
{
    public function __construct(
        private readonly Escaper $escaper,
        private readonly OrderDetails $details
    ) {
    }

    public function afterToHtml(Items $subject, string $result): string
    {
        $order = $subject->getOrder();
        $rows = $order instanceof Order ? $this->details->rows($order) : [];
        if (!$rows) {
            return $result;
        }
        $html = '<p><strong>' . $this->escaper->escapeHtml(__('Delivery Details')) . '</strong>';
        foreach ($rows as $row) {
            $html .= '<br><strong>' . $this->escaper->escapeHtml($row['label']) . '</strong> '
                . $this->escaper->escapeHtml($row['value']);
        }
        return $result . $html . '</p>';
    }
}

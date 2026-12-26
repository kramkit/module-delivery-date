<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block;

use KramKit\DeliveryDate\Model\OrderDetails as Details;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template;
use Magento\Sales\Model\Order;

class OrderDetails extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Registry $registry,
        private readonly Details $details,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getRows(): array
    {
        $order = $this->registry->registry('current_order');
        return $order instanceof Order ? $this->details->rows($order) : [];
    }
}

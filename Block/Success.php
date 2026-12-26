<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block;

use KramKit\DeliveryDate\Model\OrderDetails;
use Magento\Checkout\Model\Session;
use Magento\Framework\View\Element\Template;

class Success extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Session $checkout,
        private readonly OrderDetails $details,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getRows(): array
    {
        $id = (int)$this->checkout->getLastOrderId();
        if ($id < 1) {
            return [];
        }
        $order = $this->checkout->getLastRealOrder();
        if ((int)$order->getId() !== $id || (int)$order->getStoreId() !== (int)$this->_storeManager->getStore()->getId()) {
            return [];
        }
        return $this->details->rows($order, false);
    }
}

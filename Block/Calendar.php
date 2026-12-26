<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block;

use KramKit\DeliveryDate\Model\Calendar\ShopperAccess;
use KramKit\DeliveryDate\Model\Calendar\ShopperExport;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template;
use Magento\Sales\Model\Order;

class Calendar extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Registry $registry,
        private readonly ShopperAccess $access,
        private readonly ShopperExport $calendar,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function downloadUrl(): ?string
    {
        $action = $this->getRequest()->getFullActionName();
        if ($action === 'checkout_onepage_success') {
            $order = $this->access->successOrder();
        } elseif ($action === 'sales_order_view') {
            $order = $this->registry->registry('current_order');
            if (!$order instanceof Order || !$this->access->canView($order)) {
                return null;
            }
        } else {
            return null;
        }

        if (!$order || $this->calendar->eventTimes($order) === null) {
            return null;
        }

        $params = ['_nosid' => true, '_secure' => true];
        if ($action === 'checkout_onepage_success' && $order->getCustomerIsGuest()) {
            $this->access->allowGuestDownload($order);
        } else {
            $params['order_id'] = (int)$order->getId();
        }
        return $this->getUrl('kramkitdelivery/order/calendar', $params);
    }
}

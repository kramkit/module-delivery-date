<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Observer;

use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Draft;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class Submit implements ObserverInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly Draft $draft,
        private readonly State $state
    ) {
    }

    public function execute(Observer $observer): void
    {
        $quote = $observer->getEvent()->getQuote();
        $order = $observer->getEvent()->getOrder();
        $storeId = (int)$quote->getStoreId();
        $method = (string)$order->getShippingMethod();
        if ($quote->isVirtual() || $quote->getIsMultiShipping() || !$this->config->eligible($storeId, $method)
            || $this->state->getAreaCode() === Area::AREA_ADMINHTML
        ) {
            return;
        }
        $selection = $this->draft->read($quote, $method);
        if ($selection) {
            $order->setData('kramkit_delivery_date', $selection->date);
            $order->setData('kramkit_delivery_slot', $selection->slot);
            $order->setData('kramkit_delivery_note', $selection->note);
            $order->setData('kramkit_delivery_timezone', $this->config->timezone($storeId)->getName());
        }
    }
}

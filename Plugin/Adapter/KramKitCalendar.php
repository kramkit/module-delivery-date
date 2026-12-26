<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Plugin\Adapter;

use KramKit\DeliveryDate\Model\Config;
use Magento\Quote\Model\Quote;

class KramKitCalendar
{
    public function __construct(private readonly Config $config)
    {
    }

    public function aroundDates(object $subject, callable $proceed, Quote $quote): array
    {
        if (!$quote->isVirtual() && !$quote->getIsMultiShipping()
            && $this->config->eligible((int)$quote->getStoreId(), (string)$quote->getShippingAddress()->getShippingMethod())
        ) {
            return [];
        }
        return $proceed($quote);
    }
}

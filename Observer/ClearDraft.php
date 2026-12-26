<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Observer;

use KramKit\DeliveryDate\Model\Draft;
use KramKit\DeliveryDate\Model\Hold\Manager;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class ClearDraft implements ObserverInterface
{
    public function __construct(private readonly Draft $draft, private readonly Manager $holds)
    {
    }

    public function execute(Observer $observer): void
    {
        // QuoteManagement saves the inactive quote immediately after this event.
        $quote = $observer->getEvent()->getQuote();
        $this->holds->converted($quote);
        $this->draft->save($quote, '', null);
    }
}

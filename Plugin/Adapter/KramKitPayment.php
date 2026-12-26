<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Plugin\Adapter;

use KramKit\DeliveryDate\Model\Adapter\Choice;
use KramKit\DeliveryDate\Model\Adapter\KramKitInput;
use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Config;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;

class KramKitPayment
{
    public function __construct(
        private readonly Config $config,
        private readonly Booking $booking,
        private readonly KramKitInput $input,
        private readonly CartRepositoryInterface $carts
    ) {
    }

    public function beforePlace(object $subject, Quote $quote): void
    {
        if ($quote->isVirtual() || $quote->getIsMultiShipping()) {
            return;
        }
        $method = (string)$quote->getShippingAddress()->getShippingMethod();
        if (!$this->config->eligible((int)$quote->getStoreId(), $method)) {
            return;
        }
        $input = $this->input->read($method);
        [$date, $slot] = Choice::split($input['choice'] ?? '');
        $this->booking->choose($quote, $method, $date, $slot, $input['note'] ?? '');
        $this->carts->save($quote);
        $this->booking->holdSaved($quote, $method);
    }
}

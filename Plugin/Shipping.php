<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Plugin;

use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Draft;
use KramKit\DeliveryDate\Plugin\Adapter\KramKitDelivery;
use Magento\Checkout\Api\Data\PaymentDetailsInterface;
use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;

class Shipping
{
    public function __construct(
        private readonly CartRepositoryInterface $carts,
        private readonly Config $config,
        private readonly Booking $booking,
        private readonly Draft $draft,
        private readonly KramKitDelivery $review
    ) {
    }

    public function afterSaveAddressInformation(
        ShippingInformationManagementInterface $subject,
        PaymentDetailsInterface $result,
        $cartId,
        ShippingInformationInterface $addressInformation
    ): PaymentDetailsInterface {
        if ($this->review->isPreparingReview((int)$cartId)) {
            return $result;
        }
        /** @var Quote $quote */
        $quote = $this->carts->getActive($cartId);
        $method = $addressInformation->getShippingCarrierCode() . '_' . $addressInformation->getShippingMethodCode();
        $seconds = $this->booking->holdSaved($quote, $method);
        if ($seconds > 0 && ($attributes = $result->getExtensionAttributes())) {
            $attributes->setKramkitDeliveryHoldSeconds($seconds);
            $result->setExtensionAttributes($attributes);
        }
        return $result;
    }

    public function beforeSaveAddressInformation(
        ShippingInformationManagementInterface $subject,
        $cartId,
        ShippingInformationInterface $addressInformation
    ): void {
        /** @var Quote $quote */
        $quote = $this->carts->getActive($cartId);
        $storeId = (int)$quote->getStoreId();
        $method = $addressInformation->getShippingCarrierCode() . '_' . $addressInformation->getShippingMethodCode();
        if ($quote->isVirtual() || !$this->config->eligible($storeId, $method)) {
            $this->draft->save($quote, $method, null);
            return;
        }
        if ($this->review->isPreparingReview((int)$cartId)) {
            if ($method !== (string)$quote->getShippingAddress()->getShippingMethod()) {
                $this->draft->save($quote, $method, null);
            }
            return;
        }
        $extension = $addressInformation->getExtensionAttributes();
        $address = $addressInformation->getShippingAddress();
        $this->booking->choose(
            $quote, $method,
            (string)$extension?->getKramkitDeliveryDate(),
            (string)$extension?->getKramkitDeliverySlot(),
            (string)$extension?->getKramkitDeliveryNote(),
            (string)$address?->getCountryId(), (string)$address?->getPostcode()
        );
    }
}

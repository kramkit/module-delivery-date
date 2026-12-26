<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Adapter;

use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Draft;
use KramKit\DeliveryDate\Plugin\Adapter\KramKitDelivery;
use KramKit\DeliveryDate\Plugin\Shipping;
use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReviewTest extends TestCase
{
    public function testOnlyAddressPreparationDefersSelectionUntilReview(): void
    {
        $context = new KramKitDelivery();
        $address = $this->createStub(Address::class);
        $address->method('getShippingMethod')->willReturn('local_standard');
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(22);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('isVirtual')->willReturn(false);
        $cart = $this->createStub(CartRepositoryInterface::class);
        $cart->method('getActive')->willReturn($quote);
        $config = $this->createStub(Config::class);
        $config->method('eligible')->willReturn(true);
        $booking = $this->createMock(Booking::class);
        $booking->expects(self::once())->method('choose')->with($quote, 'local_standard', '', '', '', '', '');
        $draft = $this->createMock(Draft::class);
        $draft->expects(self::never())->method('save');
        $service = $this->createStub(ShippingInformationManagementInterface::class);
        $info = $this->createStub(ShippingInformationInterface::class);
        $info->method('getShippingCarrierCode')->willReturn('local');
        $info->method('getShippingMethodCode')->willReturn('standard');
        $info->method('getShippingAddress')->willReturn($address);
        $plugin = new Shipping($cart, $config, $booking, $draft, $context);
        $context->aroundSave(new \stdClass(), function ($cart) use ($context, $plugin, $service, $info): array {
            self::assertFalse($context->isPreparingReview(23));
            $plugin->beforeSaveAddressInformation($service, $cart->getId(), $info);
            return [$cart, []];
        }, $quote);
        self::assertFalse($context->isPreparingReview(22));
        $plugin->beforeSaveAddressInformation($service, 22, $info);
    }

    public function testFailedAddressValidationRestoresNormalShippingChecks(): void
    {
        $context = new KramKitDelivery();
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(22);
        try {
            $context->aroundSave(new \stdClass(), static function () use ($context): void {
                self::assertTrue($context->isPreparingReview(22));
                throw new RuntimeException('Address unavailable');
            }, $quote);
            self::fail('Expected address error');
        } catch (RuntimeException $error) {
            self::assertSame('Address unavailable', $error->getMessage());
        }
        self::assertFalse($context->isPreparingReview(22));
    }
}

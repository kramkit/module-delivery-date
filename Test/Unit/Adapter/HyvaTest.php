<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Adapter;

use Hyva\Checkout\Model\Magewire\Component\Evaluation\ErrorMessage;
use Hyva\Checkout\Model\Magewire\Component\EvaluationResultFactory;
use KramKit\DeliveryDate\Magewire\DeliveryDate;
use KramKit\DeliveryDate\Model\Adapter\Choice;
use KramKit\DeliveryDate\Model\Booking;
use Magento\Checkout\Model\Session;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\TestCase;

final class HyvaTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(DeliveryDate::class)) {
            self::markTestSkipped('Hyvä Checkout and Magewire are optional.');
        }
    }

    public function testShippingContextComesFromTheRepositoryAndReplacesTheOldChoice(): void
    {
        $sessionQuote = $this->quote('local_standard', '1010');
        $updatedQuote = $this->quote('local_express', '2000');
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->expects(self::exactly(2))->method('getActive')->with(42, [7])->willReturn($sessionQuote, $updatedQuote);
        $booking = $this->createMock(Booking::class);
        $booking->expects(self::exactly(2))->method('options')->willReturnCallback(static function (Quote $quote, string $method): array {
            self::assertSame($quote->getShippingAddress()->getShippingMethod(), $method);
            $express = $method === 'local_express';
            self::assertSame($express ? '2000' : '1010', $quote->getShippingAddress()->getPostcode());
            return [
                'enabled' => true, 'required' => true, 'days' => [],
                'selection' => $express ? null : ['date' => '2028-04-22', 'slot' => '13:00-14:00', 'note' => 'Café Müller'],
            ];
        });
        $component = $this->component($sessionQuote, $carts, $booking);
        $component->mount();
        self::assertSame('2028-04-22|13:00-14:00', $component->choice);
        $component->refreshOptions();
        self::assertSame('', $component->choice);
        self::assertSame('', $component->note);
        self::assertSame('local_express', $component->method);
    }

    public function testMissingRequiredSelectionIsRejectedAndSavingUsesTheActualMethod(): void
    {
        $quote = $this->quote('local_standard', '1010');
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->method('getActive')->willReturn($quote);
        $carts->expects(self::once())->method('save')->with($quote);
        $booking = $this->createMock(Booking::class);
        $booking->method('options')->willReturn(
            ['enabled' => true, 'required' => true, 'days' => [], 'selection' => null],
            ['enabled' => true, 'required' => true, 'days' => [], 'selection' => ['note' => 'Café Müller']]
        );
        $booking->expects(self::once())->method('choose')->with($quote, 'local_standard', '2028-04-22', '', 'Café Müller');
        $component = $this->component($quote, $carts, $booking);
        $component->mount();

        $factory = $this->createMock(EvaluationResultFactory::class);
        $message = $this->createStub(ErrorMessage::class);
        $factory->expects(self::once())->method('createErrorMessage')->willReturn($message);
        self::assertSame($message, $component->evaluateCompletion($factory));
        $component->choice = '2028-04-22|';
        $component->note = 'Café Müller';
        $component->save();
        self::assertSame('Delivery selection saved.', $component->message);
    }

    private function quote(string $method, string $postcode): Quote
    {
        $address = $this->createStub(Address::class);
        $address->method('getShippingMethod')->willReturn($method);
        $address->method('getPostcode')->willReturn($postcode);
        $quote = $this->createStub(Quote::class);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getStoreId')->willReturn(7);
        $quote->method('getId')->willReturn(42);
        $quote->method('getIsActive')->willReturn(true);
        return $quote;
    }

    private function component(Quote $quote, CartRepositoryInterface $carts, Booking $booking): DeliveryDate
    {
        $session = $this->createStub(Session::class);
        $session->method('getQuote')->willReturn($quote);
        return new DeliveryDate($session, $carts, $booking, $this->createStub(Choice::class));
    }
}

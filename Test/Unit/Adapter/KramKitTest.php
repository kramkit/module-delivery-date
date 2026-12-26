<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Adapter;

use KramKit\Checkout\Block\Checkout;
use KramKit\DeliveryDate\Model\Adapter\Choice;
use KramKit\DeliveryDate\Model\Adapter\KramKitInput;
use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Plugin\Adapter\KramKitBlock;
use KramKit\DeliveryDate\Plugin\Adapter\KramKitCalendar;
use KramKit\DeliveryDate\Plugin\Adapter\KramKitPayment;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KramKitTest extends TestCase
{
    public function testEligibleMethodReplacesBuiltInQuestion(): void
    {
        $config = $this->config();
        $calendar = new KramKitCalendar($config);
        $native = ['2028-04-22' => '22 Apr 2028'];
        self::assertSame([], $calendar->aroundDates(new \stdClass(), static fn () => $native, $this->quote('local_standard')));
        self::assertSame($native, $calendar->aroundDates(new \stdClass(), static fn () => $native, $this->quote('pickup_local')));

    }

    public function testSavesValidatedWindowAndUnicodeNoteOnActualQuote(): void
    {
        $quote = $this->quote('local_standard');
        $carts = $this->createMock(CartRepositoryInterface::class);
        $booking = $this->createMock(Booking::class);
        $booking->expects(self::once())->method('choose')->with($quote, 'local_standard', '2028-04-22', '13:00-14:00', 'Café Müller');
        $carts->expects(self::once())->method('save')->with($quote);
        $input = $this->input(['method' => 'local_standard', 'choice' => '2028-04-22|13:00-14:00', 'note' => 'Café Müller']);
        (new KramKitPayment($this->config(), $booking, $input, $carts))->beforePlace(new \stdClass(), $quote);
    }

    public function testMethodChangeRejectsOldInputBeforeSavingDraft(): void
    {
        $carts = $this->createMock(CartRepositoryInterface::class);
        $booking = $this->createMock(Booking::class);
        $booking->expects(self::never())->method('choose');
        $carts->expects(self::never())->method('save');
        $input = $this->input(['method' => 'another_method', 'choice' => '2028-04-22|']);
        $this->expectException(LocalizedException::class);
        (new KramKitPayment($this->config(), $booking, $input, $carts))->beforePlace(new \stdClass(), $this->quote('local_standard'));
    }

    #[DataProvider('paymentFlows')]
    public function testReviewRestoresPostedInputAndRendersAtThePaymentFlowHook(bool $redirect): void
    {
        if (!class_exists(Checkout::class)) {
            self::markTestSkipped('KramKit Checkout is optional.');
        }

        $payment = $this->createStub(Payment::class);
        $payment->method('getMethod')->willReturn('example');
        $quote = $this->quote('local_standard');
        $quote->method('getPayment')->willReturn($payment);
        $booking = $this->createMock(Booking::class);
        $booking->expects(self::once())->method('options')->with($quote, 'local_standard')->willReturn([
            'enabled' => true, 'required' => true, 'allowNote' => true, 'days' => [], 'selection' => null,
        ]);
        $labels = $this->createStub(Choice::class);
        $labels->method('labels')->willReturn(['2028-04-22|' => '22 April 2028']);
        $template = $this->createMock(Template::class);
        $template->method('setTemplate')->willReturnSelf();
        $template->expects(self::once())->method('addData')->with(self::callback(static fn (array $data): bool =>
            $data['selected'] === '2028-04-22|' && $data['note'] === 'Café Müller'));
        $template->method('toHtml')->willReturn('<delivery>');
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('createBlock')->willReturn($template);
        $subject = $this->createStub(Checkout::class);
        $subject->method('quote')->willReturn($quote);
        $subject->method('getLayout')->willReturn($layout);
        $subject->method('getData')->willReturn(['methods' => ['example' => ['before_order' => $redirect]]]);
        $input = $this->input(['method' => 'local_standard', 'choice' => '2028-04-22|', 'note' => 'Café Müller']);
        $plugin = new KramKitBlock($booking, $labels, $input, $this->config());
        if ($redirect) {
            self::assertSame('<delivery><verification>', $plugin->afterChallenge($subject, '<verification>', true));
        } else {
            self::assertSame('<verification>', $plugin->afterChallenge($subject, '<verification>', true));
            self::assertSame('<questions><delivery>', $plugin->afterPart($subject, '<questions>', 'questions'));
        }
    }

    public static function paymentFlows(): iterable
    {
        yield 'order before payment handoff' => [false];
        yield 'payment before order handoff' => [true];
    }

    private function quote(string $method): Quote
    {
        $address = $this->createStub(Address::class);
        $address->method('getShippingMethod')->willReturn($method);
        $quote = $this->createStub(Quote::class);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getStoreId')->willReturn(7);
        return $quote;
    }

    private function config(): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('eligible')->willReturnCallback(static fn (int $store, string $code) => $store === 7 && $code === 'local_standard');
        $config->method('required')->willReturn(true);
        return $config;
    }

    private function input(?array $values): KramKitInput
    {
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturn($values);
        return new KramKitInput($request);
    }
}

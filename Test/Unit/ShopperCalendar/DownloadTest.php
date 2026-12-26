<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\ShopperCalendar;

use KramKit\DeliveryDate\Block\Calendar as CalendarBlock;
use KramKit\DeliveryDate\Controller\Order\Calendar as CalendarAction;
use KramKit\DeliveryDate\Model\Calendar\ShopperAccess;
use KramKit\DeliveryDate\Model\Calendar\ShopperExport;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template\Context;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadTest extends TestCase
{
    #[DataProvider('downloads')]
    public function testDownloadSendsPrivateHeadersAndAUniformMiss(?string $state, bool $hasFile): void
    {
        $order = $state === null ? null : $this->order()->setState($state);
        $access = $this->createMock(ShopperAccess::class);
        $access->expects(self::once())->method('downloadOrder')->with('82')->willReturn($order);
        $request = $this->createMock(Http::class);
        $request->expects(self::once())->method('getParam')->with('order_id')->willReturn('82');
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_RAW)->willReturn(new Raw());

        $headers = [];
        $response = $this->createMock(HttpInterface::class);
        $response->method('setHeader')->willReturnCallback(
            static function (string $name, string $value, bool $replace) use (&$headers, $response): HttpInterface {
                self::assertTrue($replace);
                $headers[$name] = $value;
                return $response;
            }
        );
        if ($hasFile) {
            $response->expects(self::never())->method('setHttpResponseCode');
            $response->expects(self::once())->method('setBody')->with(self::stringStartsWith("BEGIN:VCALENDAR\r\n"));
        } else {
            $response->expects(self::once())->method('setHttpResponseCode')->with(404);
            $response->expects(self::once())->method('setBody')->with('');
        }

        $action = new CalendarAction($request, $access, $this->export(), $results);
        $action->execute()->renderResult($response);
        self::assertSame('private, no-store, max-age=0', $headers['Cache-Control']);
        self::assertSame('noindex, nofollow', $headers['X-Robots-Tag']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame($hasFile ? 'text/calendar; charset=UTF-8' : 'text/plain; charset=UTF-8', $headers['Content-Type']);
        self::assertSame($hasFile ? 'attachment; filename="delivery.ics"' : null, $headers['Content-Disposition'] ?? null);
    }

    public static function downloads(): iterable
    {
        yield 'authorized booked order' => [Order::STATE_PROCESSING, true];
        yield 'canceled order' => [Order::STATE_CANCELED, false];
        yield 'unauthorized or missing order' => [null, false];
    }

    #[DataProvider('pages')]
    public function testLinkAndGuestGrantAreAvailableOnTheirNativePages(string $action, bool $guest, ?array $params): void
    {
        $order = $this->order()->setCustomerIsGuest($guest);
        $access = $this->createMock(ShopperAccess::class);
        $access->method('successOrder')->willReturn($order);
        $access->method('canView')->with($order)->willReturn(!$guest);
        $access->expects($guest && $params !== null ? self::once() : self::never())
            ->method('allowGuestDownload')->with($order);
        $registry = $this->createMock(Registry::class);
        $registry->expects($action === 'sales_order_view' ? self::once() : self::never())
            ->method('registry')->with('current_order')->willReturn($order);
        $request = $this->createStub(Http::class);
        $request->method('getFullActionName')->willReturn($action);
        $url = $this->createMock(UrlInterface::class);
        if ($params !== null) {
            $url->expects(self::once())->method('getUrl')->with('kramkitdelivery/order/calendar', $params)
                ->willReturn('https://store.example.test/kramkitdelivery/order/calendar/');
        } else {
            $url->expects(self::never())->method('getUrl');
        }
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getUrlBuilder')->willReturn($url);

        $block = new CalendarBlock($context, $registry, $access, $this->export());
        self::assertSame($params ? 'https://store.example.test/kramkitdelivery/order/calendar/' : null, $block->downloadUrl());
    }

    public static function pages(): iterable
    {
        $guest = ['_nosid' => true, '_secure' => true];
        $ownOrder = $guest + ['order_id' => 82];
        yield 'guest success' => ['checkout_onepage_success', true, $guest];
        yield 'signed-in success' => ['checkout_onepage_success', false, $ownOrder];
        yield 'signed-in details' => ['sales_order_view', false, $ownOrder];
        yield 'guest details' => ['sales_guest_view', true, null];
        yield 'print layout inherits order view' => ['sales_order_print', false, null];
    }

    private function order(): Order
    {
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        return $order->setId(82)->setData('kramkit_delivery_date', '2028-01-02');
    }

    private function export(): ShopperExport
    {
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturn(str_repeat('a', 64));
        return new ShopperExport($encryptor);
    }
}

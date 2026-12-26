<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Packing;

use KramKit\DeliveryDate\Controller\Adminhtml\Dispatch\Packing;
use KramKit\DeliveryDate\Model\PackingSheet;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Block\Template;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PackingActionTest extends TestCase
{
    #[DataProvider('permissions')]
    public function testRequiresBothDispatchAndSalesViewPermissions(bool $dispatch, bool $sales, bool $allowed): void
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnMap([
            ['KramKit_DeliveryDate::dispatch', null, $dispatch],
            ['Magento_Sales::actions_view', null, $sales],
        ]);
        $context = $this->createStub(Context::class);
        $context->method('getAuthorization')->willReturn($authorization);
        $action = new Packing(
            $context, $this->createStub(OrderRepositoryInterface::class),
            $this->createStub(PackingSheet::class), $this->createStub(LayoutInterface::class)
        );
        self::assertSame($allowed, (new ReflectionMethod(Packing::class, '_isAllowed'))->invoke($action));
    }

    public static function permissions(): iterable
    {
        yield 'both' => [true, true, true];
        yield 'sales access only' => [false, true, false];
        yield 'dispatch access only' => [true, false, false];
    }

    public function testRendersOnlyTheRequestedOrderAndSetsPrivateResponseHeaders(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturn('83');
        $order = $this->createStub(Order::class);
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects(self::once())->method('get')->with(83)->willReturn($order);
        $packing = $this->createMock(PackingSheet::class);
        $packing->expects(self::once())->method('forOrder')->with($order)->willReturn(['number' => '000000083']);
        $block = $this->createMock(Template::class);
        $block->expects(self::once())->method('setTemplate')->with('KramKit_DeliveryDate::packing.phtml');
        $block->method('toHtml')->willReturn('<html>Order 83</html>');
        $layout = $this->createMock(LayoutInterface::class);
        $layout->expects(self::once())->method('createBlock')->with(Template::class)->willReturn($block);
        $headers = [];
        $result = $this->createMock(Raw::class);
        $result->method('setHeader')->willReturnCallback(static function (string $name, string $value, bool $replace) use ($result, &$headers): Raw {
            self::assertTrue($replace);
            $headers[$name] = $value;
            return $result;
        });
        $result->expects(self::once())->method('setContents')->with('<html>Order 83</html>')->willReturnSelf();
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_RAW)->willReturn($result);
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('en_US');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($results);
        $context->method('getLocaleResolver')->willReturn($locale);

        self::assertSame($result, (new Packing($context, $orders, $packing, $layout))->execute());
        self::assertSame([
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ], $headers);
    }
}

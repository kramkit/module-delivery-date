<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use KramKit\DeliveryDate\Block\Success;
use KramKit\DeliveryDate\Model\OrderDetails;
use Magento\Checkout\Model\Session;
use Magento\Framework\View\Element\Template\Context;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SuccessTest extends TestCase
{
    #[DataProvider('appointments')]
    public function testConfirmationOnlyDisplaysTheLastOrderForThisStore(int $id, int $view, ?string $date, array $values): void
    {
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->setId(123)->setStoreId(7)->setData('kramkit_delivery_date', $date)
            ->setData('kramkit_delivery_slot', '09:00-12:00')->setData('kramkit_delivery_timezone', 'Europe/Paris')
            ->setData('kramkit_delivery_note', 'Private delivery instructions');
        $session = new class ($order, $id) extends Session {
            public function __construct(private Order $testOrder, private int $lastId)
            {
            }

            public function getLastOrderId(): int
            {
                return $this->lastId;
            }

            public function getLastRealOrder(): Order
            {
                return $this->testOrder;
            }
        };
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($view);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $context = $this->createStub(Context::class);
        $context->method('getStoreManager')->willReturn($stores);
        $block = new Success($context, $session, new OrderDetails());
        self::assertSame($values, array_column($block->getRows(), 'value'));
    }

    public static function appointments(): iterable
    {
        yield 'no order in session' => [0, 7, '2028-01-02', []];
        yield 'different order' => [124, 7, '2028-01-02', []];
        yield 'different store' => [123, 8, '2028-01-02', []];
        yield 'no appointment' => [123, 7, null, []];
        yield 'appointment without private instructions' => [
            123, 7, '2028-01-02', ['2028-01-02', '09:00-12:00', 'Europe/Paris'],
        ];
    }
}

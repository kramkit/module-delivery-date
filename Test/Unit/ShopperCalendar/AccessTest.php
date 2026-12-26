<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\ShopperCalendar;

use KramKit\DeliveryDate\Model\Calendar\ShopperAccess;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Controller\AbstractController\OrderViewAuthorization;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessTest extends TestCase
{
    public function testGuestNeedsNativeSuccessAndTheSameSession(): void
    {
        $order = $this->order();
        $checkout = $this->checkout();
        $access = $this->access($checkout, $order);
        self::assertNull($access->downloadOrder(null));
        self::assertSame($order, $access->successOrder());
        $access->allowGuestDownload($order);
        self::assertSame($order, $access->downloadOrder(null));
        self::assertNull($access->downloadOrder('123'));
        self::assertNull($access->downloadOrder('124'));

        $anotherCheckout = $this->checkout();
        self::assertNull($this->access($anotherCheckout, $order)->downloadOrder(null));
    }

    #[DataProvider('guestSessionChanges')]
    public function testChangedCheckoutOrExpiredGrantDeniesGuest(string $key, mixed $value): void
    {
        $order = $this->order();
        $checkout = $this->checkout();
        $access = $this->access($checkout, $order);
        $access->allowGuestDownload($order);
        $checkout->data[$key] = $value;

        self::assertNull($access->downloadOrder(null));
    }

    public static function guestSessionChanges(): iterable
    {
        yield 'changed order' => ['getLastOrderId', 124];
        yield 'changed quote' => ['getLastQuoteId', 999];
        yield 'missing last quote' => ['getLastQuoteId', null];
        yield 'changed increment' => ['getLastRealOrderId', '00000124'];
        yield 'reopened cart' => ['getQuoteId', 33];
        yield 'new successful checkout awaiting confirmation' => ['getLastSuccessQuoteId', 33];
        yield 'revoked session' => ['kramkit_delivery_calendar_success', null];
        yield 'expired grant' => [
            'kramkit_delivery_calendar_success', ['order' => 123, 'quote' => 32, 'store' => 7, 'expires' => 1],
        ];
    }

    public function testGuestIsRestrictedToTheSameStoreAndCannotUseCustomerOrder(): void
    {
        $checkout = $this->checkout();
        $order = $this->order();
        $access = $this->access($checkout, $order, 8);
        self::assertNull($access->successOrder());
        $access->allowGuestDownload($order);
        self::assertNull($access->downloadOrder(null));

        $order->setCustomerId(36)->setCustomerIsGuest(false);
        $access = $this->access($checkout, $order);
        self::assertNull($access->successOrder());
        self::assertNull($access->downloadOrder(null));
    }

    public function testSignedInOrderUsesNativeOwnerAndVisibleStatusChecks(): void
    {
        $checkout = $this->checkout();
        $order = $this->order()->setCustomerId(36)->setCustomerIsGuest(false);
        $owner = $this->access($checkout, $order, 7, 36);
        $other = $this->access($checkout, $order, 7, 37);
        self::assertSame($order, $owner->successOrder());
        self::assertSame($order, $owner->downloadOrder('123'));
        self::assertNull($other->downloadOrder('123'));
        self::assertNull($owner->downloadOrder('124'));
        self::assertNull($owner->downloadOrder(['123']));
        self::assertNull($owner->downloadOrder('123 extra'));
        self::assertNull($owner->downloadOrder(null));
        $order->setStatus('hidden');
        self::assertNull($owner->downloadOrder('123'));
    }

    private function checkout(): CheckoutSession
    {
        return new class extends CheckoutSession {
            public array $data = ['getLastOrderId' => 123, 'getLastQuoteId' => 32, 'getLastRealOrderId' => '00000123'];

            public function __construct()
            {
            }

            public function getData($key = '', $clear = false)
            {
                return $this->data[$key] ?? null;
            }

            public function getQuoteId()
            {
                return $this->data['getQuoteId'] ?? null;
            }

            public function __call($method, $args)
            {
                if ($method === 'setData') {
                    $this->data[$args[0]] = $args[1];
                    return $this;
                }
                return $this->data[$method] ?? null;
            }
        };
    }

    private function order(): Order
    {
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        return $order->setId(123)->setIncrementId('00000123')->setQuoteId(32)->setStoreId(7)
            ->setCustomerIsGuest(true)->setStatus('pending');
    }

    private function access(CheckoutSession $checkout, Order $order, int $storeId = 7, ?int $customerId = null): ShopperAccess
    {
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('get')->willReturnCallback(static function (int $id) use ($order): Order {
            if ($id !== (int)$order->getId()) {
                throw new NoSuchEntityException();
            }
            return $order;
        });
        $customer = $this->createStub(CustomerSession::class);
        $customer->method('isLoggedIn')->willReturn($customerId !== null);
        $customer->method('getCustomerId')->willReturn($customerId);
        $config = $this->createStub(Config::class);
        $config->method('getVisibleOnFrontStatuses')->willReturn(['pending']);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($storeId);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        return new ShopperAccess($checkout, $customer, $orders, new OrderViewAuthorization($customer, $config), $stores);
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Controller\AbstractController\OrderViewAuthorizationInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

class ShopperAccess
{
    private const GRANT = 'kramkit_delivery_calendar_success';
    private const GRANT_SECONDS = 900;

    public function __construct(
        private readonly CheckoutSession $checkout,
        private readonly CustomerSession $customer,
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderViewAuthorizationInterface $orderView,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** The native success action consumes last_success_quote_id before rendering its layout. */
    public function successOrder(): ?Order
    {
        $order = $this->load((int)$this->checkout->getLastOrderId());
        if (!$order || !$this->matchesCheckout($order)) {
            return null;
        }

        if ($this->customer->isLoggedIn()) {
            return $this->canView($order) ? $order : null;
        }
        return $this->isGuestOrder($order) && $this->guestCheckoutIsCurrent() ? $order : null;
    }

    /** Called from the native success layout once a downloadable appointment is confirmed. */
    public function allowGuestDownload(Order $order): void
    {
        $grant = $this->checkout->getData(self::GRANT);
        if ((int)($grant['order'] ?? 0) !== (int)$order->getId()) {
            $this->checkout->setData(self::GRANT, [
                'order' => (int)$order->getId(),
                'quote' => (int)$order->getQuoteId(),
                'store' => (int)$order->getStoreId(),
                'expires' => time() + self::GRANT_SECONDS,
            ]);
        }
    }

    public function canView(Order $order): bool
    {
        return $this->customer->isLoggedIn() && $this->orderView->canView($order);
    }

    public function downloadOrder(mixed $requestedId): ?Order
    {
        if ($this->customer->isLoggedIn()) {
            if (!is_int($requestedId) && (!is_string($requestedId) || !ctype_digit($requestedId))) {
                return null;
            }
            $id = filter_var($requestedId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $order = $id === false ? null : $this->load($id);
            return $order && $this->canView($order) ? $order : null;
        }

        if ($requestedId !== null) {
            return null;
        }
        $grant = $this->checkout->getData(self::GRANT);
        $id = (int)$this->checkout->getLastOrderId();
        if ($id < 1 || $id !== ($grant['order'] ?? null) || time() >= ($grant['expires'] ?? 0)
            || (int)$this->checkout->getLastQuoteId() !== ($grant['quote'] ?? null)
            || (int)$this->stores->getStore()->getId() !== ($grant['store'] ?? null)
            || !$this->guestCheckoutIsCurrent()
        ) {
            return null;
        }

        $order = $this->load($id);
        return $order && $this->isGuestOrder($order) && $this->matchesCheckout($order) ? $order : null;
    }

    private function load(int $id): ?Order
    {
        if ($id < 1) {
            return null;
        }
        try {
            $order = $this->orders->get($id);
            return $order instanceof Order && (int)$order->getId() === $id ? $order : null;
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    private function matchesCheckout(Order $order): bool
    {
        $quoteId = (int)$this->checkout->getLastQuoteId();
        $increment = (string)$this->checkout->getLastRealOrderId();
        return $quoteId > 0
            && $quoteId === (int)$order->getQuoteId()
            && $increment !== ''
            && $increment === (string)$order->getIncrementId()
            && (int)$order->getStoreId() === (int)$this->stores->getStore()->getId();
    }

    private function guestCheckoutIsCurrent(): bool
    {
        return !$this->checkout->getQuoteId() && !$this->checkout->getLastSuccessQuoteId();
    }

    private function isGuestOrder(Order $order): bool
    {
        return (bool)$order->getCustomerIsGuest() && !(int)$order->getCustomerId();
    }
}

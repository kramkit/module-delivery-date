<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Draft;
use KramKit\DeliveryDate\Model\Hold\Manager;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\CartMutexInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\LoadQuoteByIdMutex;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;

class CartDeliveryDate
{
    public function __construct(
        private readonly Booking $booking,
        private readonly CartLookup $lookup,
        private readonly CartMutexInterface $cartMutex,
        private readonly LoadQuoteByIdMutex $quoteMutex,
        private readonly QuoteResource $quoteResource,
        private readonly Manager $holds
    ) {
    }

    public function options(Quote $cart): array
    {
        return $this->booking->options($cart, (string)$cart->getShippingAddress()->getShippingMethod());
    }

    public function save(Quote $cart, string $date, string $slot, string $note): bool
    {
        $id = (int)$cart->getId();
        $customerId = (int)$cart->getCustomerId();
        $storeId = (int)$cart->getStoreId();

        $save = fn (): ?string => $this->quoteMutex->execute(
            [$id],
            function (array $lockedQuotes) use ($id, $customerId, $storeId, $date, $slot, $note): ?string {
                if (!isset($lockedQuotes[0])) {
                    throw new NoSuchEntityException(__('The cart is unavailable in this store.'));
                }
                $quote = $this->lookup->inScope($lockedQuotes[0], $customerId, $storeId);
                $method = (string)$quote->getShippingAddress()->getShippingMethod();
                try {
                    $this->booking->choose($quote, $method, $date, $slot, $note, reserveUnderLock: true);
                } catch (LocalizedException $e) {
                    throw new InputException(__($e->getRawMessage(), $e->getParameters()), $e);
                }
                $selection = $quote->getData(Draft::FIELD);
                $this->quoteResource->getConnection()->update(
                    $this->quoteResource->getMainTable(),
                    [Draft::FIELD => $selection],
                    ['entity_id = ?' => $id]
                );
                return $selection;
            }
        );
        $selection = $this->cartMutex->execute(
            $id, fn (): ?string => $this->holds->guard($storeId, $date, $save)
        );
        $cart->setData(Draft::FIELD, $selection);
        return true;
    }
}

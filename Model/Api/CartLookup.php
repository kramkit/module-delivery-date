<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;

class CartLookup
{
    public function __construct(
        private readonly CartRepositoryInterface $carts,
        private readonly MaskedQuoteIdToQuoteIdInterface $maskedId,
        private readonly QuoteResource $quoteResource
    ) {
    }

    public function customer(int $customerId, int $storeId): Quote
    {
        if ($customerId < 1) {
            throw new NoSuchEntityException(__('The cart is unavailable in this store.'));
        }
        try {
            return $this->active($customerId, $storeId);
        } catch (NoSuchEntityException $e) {
            throw new NoSuchEntityException(__('The cart is unavailable in this store.'), $e);
        }
    }

    public function masked(string $cartId, int $customerId, int $storeId): Quote
    {
        if ($cartId === '' || strlen($cartId) > 32) {
            throw new NoSuchEntityException(__('The cart is unavailable in this store.'));
        }
        try {
            return $this->active($customerId, $storeId, $this->maskedId->execute($cartId));
        } catch (NoSuchEntityException $e) {
            throw new NoSuchEntityException(__('The cart is unavailable in this store.'), $e);
        }
    }

    public function inScope(CartInterface $cart, int $customerId, int $storeId): Quote
    {
        if (!$cart instanceof Quote || !$cart->getIsActive() || (int)$cart->getStoreId() !== $storeId
            || (int)$cart->getCustomerId() !== $customerId
        ) {
            throw new NoSuchEntityException(__('The cart is unavailable in this store.'));
        }
        return $cart;
    }

    private function active(int $customerId, int $storeId, ?int $cartId = null): Quote
    {
        if ($storeId < 1) {
            throw new NoSuchEntityException(__('The cart is unavailable in this store.'));
        }
        // The repository can normalize a hydrated quote to the request's store view.
        $db = $this->quoteResource->getConnection();
        $query = $db->select()->from($this->quoteResource->getMainTable(), ['entity_id'])
            ->where('store_id = ?', $storeId)
            ->where('is_active = ?', 1);
        if ($customerId === 0) {
            $query->where('(customer_id IS NULL OR customer_id = ?)', 0);
        } else {
            $query->where('customer_id = ?', $customerId);
        }
        if ($cartId !== null) {
            $query->where('entity_id = ?', $cartId);
        } else {
            $query->order(['updated_at DESC', 'entity_id DESC']);
        }
        $id = (int)$db->fetchOne($query->limit(1));
        if ($id < 1) {
            throw new NoSuchEntityException(__('The cart is unavailable in this store.'));
        }
        return $this->inScope($this->carts->getActive($id, [$storeId]), $customerId, $storeId);
    }
}

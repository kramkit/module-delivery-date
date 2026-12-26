<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Resolver;

use KramKit\DeliveryDate\Model\Api\CartLookup;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Quote\Model\Quote;
use Magento\QuoteGraphQl\Model\Cart\GetCartForUser;

class Cart
{
    public function __construct(
        private readonly CartLookup $lookup,
        private readonly GetCartForUser $getCartForUser
    ) {
    }

    public function get(string $cartId, ContextInterface $context): Quote
    {
        if ($cartId === '') {
            throw new GraphQlInputException(__('Provide the masked cart ID.'));
        }
        $customerId = (int)$context->getUserId();
        $attributes = $context->getExtensionAttributes();
        if ($customerId > 0 && !$attributes->getIsCustomer()) {
            throw new GraphQlAuthorizationException(__('The current user cannot access this cart.'));
        }
        $storeId = (int)$attributes->getStore()->getId();

        try {
            // Native cart authorization may update currency and store, so enforce scope first.
            $this->lookup->masked($cartId, $customerId, $storeId);
            $cart = $this->getCartForUser->execute($cartId, $context->getUserId(), $storeId);
            return $this->lookup->inScope($cart, $customerId, $storeId);
        } catch (NoSuchEntityException $e) {
            throw new GraphQlNoSuchEntityException(__('The cart is unavailable in this store.'), $e);
        }
    }
}

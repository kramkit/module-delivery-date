<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Plugin\Adapter;

use Magento\Quote\Model\Quote;

/** KramKit first saves the address to calculate rates. The picker appears on the following review page. */
class KramKitDelivery
{
    private ?int $reviewCart = null;

    public function aroundSave(object $subject, callable $proceed, Quote $quote, ...$arguments): array
    {
        $previous = $this->reviewCart;
        $this->reviewCart = (int)$quote->getId();
        try {
            return $proceed($quote, ...$arguments);
        } finally {
            $this->reviewCart = $previous;
        }
    }

    public function isPreparingReview(int $cartId): bool
    {
        return $cartId > 0 && $cartId === $this->reviewCart;
    }
}

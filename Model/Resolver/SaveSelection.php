<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Resolver;

use KramKit\DeliveryDate\Model\Api\CartDeliveryDate;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Quote\Model\CartLockedException;
use Magento\QuoteGraphQl\Model\Cart\CheckCartCheckoutAllowance;

class SaveSelection implements ResolverInterface
{
    public function __construct(
        private readonly Cart $cart,
        private readonly CartDeliveryDate $deliveryDate,
        private readonly CheckCartCheckoutAllowance $checkCartCheckoutAllowance
    ) {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): bool
    {
        $input = $args['input'] ?? [];
        if (!isset($input['date'])) {
            throw new GraphQlInputException(__('Provide a delivery date or an empty string to clear the selection.'));
        }
        $cart = $this->cart->get($input['cart_id'] ?? '', $context);
        $this->checkCartCheckoutAllowance->execute($cart);

        try {
            return $this->deliveryDate->save($cart, $input['date'], $input['slot'] ?? '', $input['note'] ?? '');
        } catch (NoSuchEntityException $e) {
            throw new GraphQlNoSuchEntityException(__('The cart is unavailable in this store.'), $e);
        } catch (CartLockedException | InputException $e) {
            throw new GraphQlInputException(__($e->getRawMessage(), $e->getParameters()), $e);
        }
    }
}

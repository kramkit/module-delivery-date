<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Resolver;

use KramKit\DeliveryDate\Model\Api\CartDeliveryDate;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

class Options implements ResolverInterface
{
    public function __construct(
        private readonly Cart $cart,
        private readonly CartDeliveryDate $deliveryDate
    ) {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        $options = $this->deliveryDate->options($this->cart->get($args['cart_id'] ?? '', $context));
        $options['allow_note'] = $options['allowNote'];
        unset($options['allowNote']);
        return $options;
    }
}

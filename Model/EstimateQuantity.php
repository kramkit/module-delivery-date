<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use Magento\Framework\Exception\LocalizedException;

final class EstimateQuantity
{
    public const MAX = 100000;

    public static function parse(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[0-9]{1,6}\z/', $value) !== 1
            || (int)$value < 1 || (int)$value > self::MAX
        ) {
            throw new LocalizedException(__('Enter a whole quantity between 1 and %1.', self::MAX));
        }

        return (string)(int)$value;
    }
}

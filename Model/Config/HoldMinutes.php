<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Config;

final class HoldMinutes
{
    public static function parse(mixed $value): ?int
    {
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/\A(?:[0-9]|[12][0-9]|30)\z/', (string)$value)
        ) {
            return null;
        }
        return (int)$value;
    }
}

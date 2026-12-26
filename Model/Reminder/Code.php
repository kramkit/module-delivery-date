<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Reminder;

final class Code
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function issue(): string
    {
        $bytes = random_bytes(20);
        $value = '';
        for ($i = 0; $i < 20; $i++) {
            $value .= self::ALPHABET[ord($bytes[$i]) & 31];
        }
        return implode('-', str_split($value, 5));
    }

    public static function normalize(#[\SensitiveParameter] string $input): ?string
    {
        if (strlen($input) > 64) {
            return null;
        }
        $value = strtoupper(str_replace([' ', '-', "\r", "\n", "\t"], '', $input));
        return strlen($value) === 20 && strspn($value, self::ALPHABET) === 20 ? $value : null;
    }

    public static function digest(#[\SensitiveParameter] string $value): string
    {
        return hash('sha256', $value);
    }

    /** The stored tag binds the code to the recipient without retaining another copy of their address. */
    public static function recipient(#[\SensitiveParameter] string $value, #[\SensitiveParameter] string $email): string
    {
        return hash_hmac('sha256', $email, $value);
    }
}

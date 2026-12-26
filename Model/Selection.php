<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use Magento\Framework\Exception\LocalizedException;

final readonly class Selection
{
    private function __construct(
        public string $date,
        public string $slot,
        public string $note
    ) {
    }

    public static function fromInput(
        string $date,
        string $slot,
        string $note,
        bool $required,
        bool $allowNote
    ): ?self {
        $note = trim(str_replace(["\r\n", "\r"], "\n", $note), " \t\n");
        if ($date === '') {
            if ($required || $slot !== '' || $note !== '') {
                throw new LocalizedException(__('Choose a delivery date in the shipping step.'));
            }
            return null;
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            || ($slot !== '' && !preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/D', $slot))
        ) {
            throw new LocalizedException(__('Choose a date and time from the available delivery options.'));
        }
        if ($note !== '' && (!$allowNote || !mb_check_encoding($note, 'UTF-8')
            || mb_strlen($note, 'UTF-8') > 250 || preg_match('/[<>\x00-\x09\x0b-\x1f\x7f]/u', $note))
        ) {
            throw new LocalizedException(__('Use up to 250 plain text characters for delivery instructions.'));
        }
        return new self($date, $slot, $note);
    }
}

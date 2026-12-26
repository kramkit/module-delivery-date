<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Adapter;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;

class KramKitInput
{
    public function __construct(private readonly Http $request)
    {
    }

    /** @return array{choice:string,note:string}|null */
    public function read(string $method): ?array
    {
        $input = $this->request->getPostValue('kramkit_delivery');
        if ($input === null) {
            return null;
        }
        if (!is_array($input) || ($input['method'] ?? null) !== $method
            || !is_string($input['choice'] ?? '') || !is_string($input['note'] ?? '')
        ) {
            throw new LocalizedException(__('Delivery options changed. Choose a delivery date again.'));
        }
        return ['choice' => $input['choice'] ?? '', 'note' => $input['note'] ?? ''];
    }
}

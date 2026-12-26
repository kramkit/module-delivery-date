<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;

class Draft
{
    public const FIELD = 'kramkit_delivery_selection';

    public function __construct(
        private readonly Config $config,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function save(Quote $quote, string $method, ?Selection $selection): void
    {
        if (!$selection) {
            $quote->setData(self::FIELD, null);
            return;
        }

        $storeId = (int)$quote->getStoreId();
        $data = [
            'store' => $storeId,
            'timezone' => $this->config->timezone($storeId)->getName(),
            'method' => $method,
            'date' => $selection->date,
            'slot' => $selection->slot,
            'note' => $selection->note,
        ];
        $quote->setData(self::FIELD, $this->encryptor->encrypt(json_encode($data, JSON_THROW_ON_ERROR)));
    }

    public function read(Quote $quote, string $method): ?Selection
    {
        $storeId = (int)$quote->getStoreId();
        $encoded = (string)$quote->getData(self::FIELD);
        if ($encoded === '') {
            return Selection::fromInput('', '', '', $this->config->required($storeId), false);
        }
        $data = json_decode($this->encryptor->decrypt($encoded), true);
        if (($data['store'] ?? null) !== $storeId || ($data['method'] ?? null) !== $method
            || ($data['timezone'] ?? null) !== $this->config->timezone($storeId)->getName()
            || !is_string($data['date'] ?? null) || !is_string($data['slot'] ?? null)
            || !is_string($data['note'] ?? null)
        ) {
            throw new LocalizedException(__('Delivery options changed. Choose a delivery date again.'));
        }
        return Selection::fromInput($data['date'], $data['slot'], $data['note'], true, $this->config->allowNote($storeId));
    }
}

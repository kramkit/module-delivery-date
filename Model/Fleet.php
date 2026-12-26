<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/** An owner store defines the calendar, daily quota and lock namespace for all of its storefronts. */
class Fleet
{
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function owner(int $storeId): int
    {
        $code = $this->ownerCode($storeId);
        if ($code === '') {
            return $storeId;
        }
        $owner = $this->stores->getStore($code);
        $id = (int)$owner->getId();
        if (!$id || !in_array($this->ownerCode($id), ['', $code], true)
            || $this->timezone($id) !== $this->timezone($storeId)
        ) {
            throw new LocalizedException(__('Select a delivery calendar owner in the same time zone without a forwarding chain.'));
        }
        return $id;
    }

    /** @return list<int> Include bookings from disabled and inactive views until canceled. */
    public function members(int $storeId): array
    {
        $ownerId = $this->owner($storeId);
        $ownerCode = $this->stores->getStore($ownerId)->getCode();
        $members = [$ownerId];
        foreach ($this->stores->getStores() as $store) {
            $id = (int)$store->getId();
            if ($id !== $ownerId && $this->ownerCode($id) === $ownerCode) {
                $members[] = $id;
            }
        }
        return $members;
    }

    private function ownerCode(int $storeId): string
    {
        return trim((string)$this->config->getValue(
            'kramkit_deliverydate/operations/fleet',
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    private function timezone(int $storeId): string
    {
        return (string)$this->config->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $storeId);
    }
}

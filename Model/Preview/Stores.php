<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Preview;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Stores
{
    public function __construct(private readonly StoreManagerInterface $stores)
    {
    }

    /** @return array<int, string> Store view IDs and their labels, with the preferred store view first. */
    public function options(string $scope, int $scopeId): array
    {
        if ($scope === 'stores' && $scopeId > 0) {
            return [$scopeId => $this->stores->getStore($scopeId)->getName()];
        }

        if ($scope === 'websites' && $scopeId > 0) {
            $website = $this->stores->getWebsite($scopeId);
            $preferred = $website->getDefaultStore();
        } elseif ($scope === 'default' && $scopeId === 0) {
            $preferred = $this->stores->getDefaultStoreView();
        } else {
            throw new LocalizedException(__('Choose a valid delivery configuration scope.'));
        }

        $options = [];
        foreach ($this->stores->getStores() as $store) {
            $websiteId = (int)$store->getWebsiteId();
            if ($scope === 'websites' && $websiteId !== $scopeId) {
                continue;
            }

            $id = (int)$store->getId();
            $options[$id] = sprintf('%s (%s)', $store->getName(), $store->getCode());
        }

        if ($preferred && isset($options[(int)$preferred->getId()])) {
            $id = (int)$preferred->getId();
            $options = [$id => $options[$id]] + $options;
        }

        return $options;
    }

    public function name(int $storeId): string
    {
        return $this->stores->getStore($storeId)->getName();
    }
}

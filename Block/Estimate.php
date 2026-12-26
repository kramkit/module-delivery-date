<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block;

use KramKit\DeliveryDate\Model\Config;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type;
use Magento\Directory\Model\ResourceModel\Country\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template;
use Magento\Store\Model\StoreManagerInterface;

class Estimate extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Registry $registry,
        private readonly CollectionFactory $countryCollections,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _toHtml(): string
    {
        $storeId = (int)$this->stores->getStore()->getId();
        $method = $this->config->operation($storeId, 'estimate_method');
        if (!$this->config->eligible($storeId, $method)) {
            return '';
        }
        if (!$this->isCart()) {
            $product = $this->product();
            if ($product === null || !$product->getId()) {
                return '';
            }
            if ($product->isComposite()) {
                try {
                    if ($this->config->workload($storeId) !== null || $this->config->operation($storeId, 'item_schedules') !== '') {
                        return '';
                    }
                } catch (LocalizedException) {
                    return '';
                }
            }
        }

        return parent::_toHtml();
    }

    public function isCart(): bool
    {
        return $this->getData('estimate_scope') === 'cart';
    }

    public function productId(): int
    {
        return (int)$this->product()?->getId();
    }

    public function allowsQuantity(): bool
    {
        return $this->product()?->getTypeId() === Type::TYPE_SIMPLE;
    }

    private function product(): ?Product
    {
        $product = $this->registry->registry('current_product');
        return $product instanceof Product && !$product->isVirtual() ? $product : null;
    }

    public function countries(): array
    {
        return $this->countryCollections->create()->loadByStore($this->stores->getStore())->toOptionArray(false);
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use KramKit\DeliveryDate\Model\Hold\Manager;
use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;

class CheckoutConfig implements ConfigProviderInterface
{
    public function __construct(
        private readonly Session $session,
        private readonly Config $config,
        private readonly Draft $draft,
        private readonly Manager $holds
    ) {
    }

    public function getConfig(): array
    {
        $quote = $this->session->getQuote();
        $storeId = (int)$quote->getStoreId();
        if (!$this->config->enabled($storeId) || $quote->isVirtual() || $quote->getIsMultiShipping()) {
            return ['kramkitDeliveryDate' => ['enabled' => false]];
        }
        $method = (string)$quote->getShippingAddress()->getShippingMethod();
        $holdMinutes = $this->config->holdMinutes($storeId);
        $holdSeconds = 0;
        $selection = null;
        if ($this->config->eligible($storeId, $method)) {
            try {
                $choice = $this->draft->read($quote, $method);
            } catch (LocalizedException) {
                $choice = null;
            }
            if ($choice) {
                $selection = [
                    'method' => $method,
                    'date' => $choice->date,
                    'slot' => $choice->slot,
                    'note' => $choice->note,
                ];
                if ($holdMinutes > 0) {
                    $holdSeconds = $this->holds->remaining($quote, $method, $choice);
                }
            }
        }
        return ['kramkitDeliveryDate' => [
            'enabled' => true,
            'methods' => $this->config->methods($storeId),
            'required' => $this->config->required($storeId),
            'allowNote' => $this->config->allowNote($storeId),
            'selection' => $selection,
            'holdMinutes' => $holdMinutes,
            'holdSeconds' => $holdSeconds,
        ]];
    }
}

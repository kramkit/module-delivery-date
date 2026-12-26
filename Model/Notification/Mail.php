<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Notification;

use KramKit\DeliveryDate\Model\Config;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Sales\Model\Order\Email\Container\OrderIdentity;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;

class Mail
{
    private const TEMPLATE = 'kramkit_delivery_date_change_confirmation';

    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $scope,
        private readonly TransportBuilderFactory $builders,
        private readonly StateInterface $inlineTranslation,
        private readonly Emulation $emulation
    ) {
    }

    public function enabled(int $storeId): bool
    {
        return $this->config->enabled($storeId)
            && $this->config->operation($storeId, 'notify') === '1'
            && $this->transportEnabled($storeId);
    }

    public function transportEnabled(int $storeId): bool
    {
        return !$this->scope->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function prepare(array $order): TransportInterface
    {
        return $this->build($order, self::TEMPLATE, []);
    }

    public function reminder(array $order, string $url, string $code): TransportInterface
    {
        return $this->build($order, 'kramkit_delivery_date_reminder', ['reply_url' => $url, 'reply_code' => $code]);
    }

    private function build(array $order, string $template, array $extra): TransportInterface
    {
        $storeId = (int)$order['store_id'];
        $sender = $this->scope->getValue(OrderIdentity::XML_PATH_EMAIL_IDENTITY, ScopeInterface::SCOPE_STORE, $storeId);
        $wasEnabled = $this->inlineTranslation->isEnabled();
        $this->inlineTranslation->disable();
        try {
            $builder = $this->builders->create()
                ->setTemplateIdentifier($template)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($extra + [
                    'order_number' => (string)$order['increment_id'],
                    'delivery_date' => (string)$order['kramkit_delivery_date'],
                    'delivery_slot' => (string)$order['kramkit_delivery_slot'],
                    'delivery_timezone' => (string)$order['kramkit_delivery_timezone'],
                ])
                ->setFromByScope($sender, $storeId)
                ->addTo($order['customer_email']);
            try {
                return $builder->getTransport();
            } catch (\Throwable $error) {
                $this->emulation->stopEnvironmentEmulation();
                throw $error;
            }
        } finally {
            if ($wasEnabled) {
                $this->inlineTranslation->enable();
            } else {
                $this->inlineTranslation->disable();
            }
        }
    }
}

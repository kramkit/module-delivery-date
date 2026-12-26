<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block;

use KramKit\DeliveryDate\Model\Adapter\Choice;
use KramKit\DeliveryDate\Model\Reschedule;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template;
use Magento\Sales\Model\Order;

class Change extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Registry $registry,
        private readonly State $state,
        private readonly UserContextInterface $user,
        private readonly AuthorizationInterface $acl,
        private readonly Reschedule $reschedule,
        private readonly Choice $choice,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function details(): array
    {
        $order = $this->registry->registry('current_order');
        if (!$order instanceof Order || !$order->getData('kramkit_delivery_date')) {
            return [];
        }
        $admin = $this->state->getAreaCode() === Area::AREA_ADMINHTML;
        if ($admin ? !$this->acl->isAllowed('KramKit_DeliveryDate::reschedule')
            : $this->user->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER
        ) {
            return [];
        }
        $id = (int)$order->getId();
        try {
            $days = $this->reschedule->options($order, $admin ? 'admin' : 'customer', (int)$this->user->getUserId());
            $choices = $this->choice->labels($days);
            unset($choices[Choice::value(
                (string)$order->getData('kramkit_delivery_date'), (string)$order->getData('kramkit_delivery_slot')
            )]);
            return [
                'id' => $id, 'revision' => (int)$order->getData('kramkit_delivery_revision'),
                'zone' => $order->getData('kramkit_delivery_timezone'),
                'action' => $this->getUrl($admin ? 'kramkit_deliverydate/order/change' : 'kramkitdelivery/order/change'),
                'allowed' => (bool)$days, 'choices' => $choices,
                'history' => $admin ? $this->reschedule->history($id) : [],
            ];
        } catch (\Exception $error) {
            $this->_logger->error('Delivery change options could not be loaded.', ['exception' => $error]);
            return [];
        }
    }
}

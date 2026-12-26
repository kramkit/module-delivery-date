<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Adminhtml\Dispatch;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;

abstract class RecoveryAction extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_DeliveryDate::dispatch';

    protected function _isAllowed()
    {
        return parent::_isAllowed()
            && $this->_authorization->isAllowed('Magento_Sales::actions_view')
            && $this->_authorization->isAllowed('KramKit_DeliveryDate::reschedule');
    }

    protected function schedule(array $params)
    {
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}

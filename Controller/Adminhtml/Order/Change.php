<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Adminhtml\Order;

use KramKit\DeliveryDate\Model\ChangeRequest;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Psr\Log\LoggerInterface;

class Change extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_DeliveryDate::reschedule';

    public function __construct(
        Action\Context $context,
        private readonly ChangeRequest $change,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('Magento_Sales::actions_view');
    }

    public function execute()
    {
        try {
            $this->change->execute($this->getRequest(), 'admin', (int)$this->_auth->getUser()->getId());
            $this->messageManager->addSuccessMessage(__('The delivery has been rescheduled.'));
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Admin delivery change failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Check the current delivery before trying again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('sales/order/view', [
            'order_id' => (int)$this->getRequest()->getParam('order_id'),
        ]);
    }
}

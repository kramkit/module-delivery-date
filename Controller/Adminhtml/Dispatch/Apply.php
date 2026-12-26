<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Adminhtml\Dispatch;

use KramKit\DeliveryDate\Model\Recovery\Plans;
use KramKit\DeliveryDate\Model\Reschedule;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Apply extends RecoveryAction
{
    public function __construct(
        Context $context,
        private readonly Plans $plans,
        private readonly Reschedule $reschedule,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $back = [];
        try {
            $admin = (int)$this->_auth->getUser()->getId();
            $post = $this->getRequest()->getPostValue();
            $plan = $this->plans->consume($post['token'] ?? null, $admin);
            $back = ['store' => $plan['store'], 'date' => $plan['date']];
            if (($post['confirm'] ?? null) !== '1' || !is_string($post['reason'] ?? null)) {
                throw new LocalizedException(__('Review the proposed deliveries and confirm all changes.'));
            }
            $this->reschedule->applyPlan($plan, $admin, $post['reason']);
            $this->messageManager->addSuccessMessage(
                count($plan['moves']) === 1
                    ? __('The delivery has been rescheduled.')
                    : __('Deliveries rescheduled for %1 orders.', count($plan['moves']))
            );
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage(
                __('No changes were applied. %1', $error->getMessage())
            );
        } catch (\Throwable $error) {
            $this->logger->error('Delivery batch update failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Check the current schedule before trying again.'));
        }
        return $this->schedule($back);
    }
}

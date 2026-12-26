<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Adminhtml\Dispatch;

use KramKit\DeliveryDate\Model\Reminder\Access;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Resolve extends RecoveryAction
{
    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $back = [];
        try {
            $post = $this->getRequest()->getPostValue();
            $idFilter = ['options' => ['min_range' => 1, 'max_range' => 4294967295]];
            $store = filter_var($post['store'] ?? null, FILTER_VALIDATE_INT, $idFilter);
            $reminder = filter_var($post['reminder_id'] ?? null, FILTER_VALIDATE_INT, $idFilter);
            $date = $post['date'] ?? null;
            $admin = (int)$this->_auth->getUser()?->getId();
            if (!$store || !is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            ) {
                throw new LocalizedException(__('Reload the schedule and select a help request.'));
            }
            $back = ['store' => $store, 'date' => $date];
            if (!$reminder || !$admin) {
                throw new LocalizedException(__('Reload the schedule and select a help request.'));
            }
            $this->access->resolve($store, $date, $reminder, $admin);
            $this->messageManager->addSuccessMessage(__('The help request was marked as contacted.'));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Delivery reminder follow-up failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Unable to record the follow-up. Reload the schedule.'));
        }
        return $this->schedule($back);
    }
}

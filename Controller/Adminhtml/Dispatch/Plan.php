<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Adminhtml\Dispatch;

use KramKit\DeliveryDate\Model\Recovery\Planner;
use KramKit\DeliveryDate\Model\Recovery\Plans;
use KramKit\DeliveryDate\Model\Recovery\Request;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;

class Plan extends RecoveryAction
{
    public function __construct(
        Context $context,
        private readonly PageFactory $pages,
        private readonly Planner $planner,
        private readonly Plans $plans,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $back = [];
        try {
            $admin = (int)$this->_auth->getUser()->getId();
            $request = Request::fromPost($this->getRequest()->getPostValue());
            $back = ['store' => $request->store, 'date' => $request->date];
            $plan = $this->planner->preview($request, $admin);
            $page = $this->pages->create();
            $page->setActiveMenu(self::ADMIN_RESOURCE);
            $page->getConfig()->getTitle()->prepend(__('Review delivery changes'));
            $plan['token'] = $this->plans->remember($plan, $admin);
            $page->getLayout()->getBlock('kramkit.deliverydate.recovery')->setData('plan', $plan);
            $page->setHeader('Cache-Control', 'private, no-store', true);
            return $page;
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Delivery preview failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Unable to preview delivery changes. Reload the schedule.'));
        }
        return $this->schedule($back);
    }
}

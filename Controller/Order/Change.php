<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Order;

use KramKit\DeliveryDate\Model\ChangeRequest;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;

class Change implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Session $session,
        private readonly ChangeRequest $change,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirects,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Redirect
    {
        $redirect = $this->redirects->create();
        if (!$this->session->isLoggedIn()) {
            return $redirect->setPath('customer/account/login');
        }
        try {
            $this->change->execute($this->request, 'customer', (int)$this->session->getCustomerId());
            $this->messages->addSuccessMessage(__('Your delivery has been rescheduled.'));
        } catch (LocalizedException $e) {
            $this->messages->addErrorMessage($e->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Delivery change failed.', ['exception' => $error]);
            $this->messages->addErrorMessage(__('Check the current delivery before trying again.'));
        }
        return $redirect->setPath('sales/order/view', ['order_id' => (int)$this->request->getParam('order_id')]);
    }
}

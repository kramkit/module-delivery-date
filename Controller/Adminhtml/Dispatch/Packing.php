<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Adminhtml\Dispatch;

use KramKit\DeliveryDate\Model\PackingSheet;
use Magento\Backend\App\Action;
use Magento\Backend\Block\Template;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\LayoutInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

class Packing extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_DeliveryDate::dispatch';

    public function __construct(
        Action\Context $context,
        private readonly OrderRepositoryInterface $orders,
        private readonly PackingSheet $packing,
        private readonly LayoutInterface $layout
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('Magento_Sales::actions_view');
    }

    public function execute(): ResultInterface
    {
        $orderId = filter_var($this->getRequest()->getParam('order_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            $order = $orderId === false ? null : $this->orders->get($orderId);
            if (!$order instanceof Order) {
                throw new LocalizedException(__('Choose a scheduled order to print a packing sheet.'));
            }
            $data = $this->packing->forOrder($order);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
            return $this->resultRedirectFactory->create()->setPath('kramkit_deliverydate/dispatch/index');
        }

        $block = $this->layout->createBlock(Template::class);
        $block->setTemplate('KramKit_DeliveryDate::packing.phtml');
        $block->setData('sheet', $data);
        $block->setData('lang', str_replace('_', '-', $this->_localeResolver->getLocale()));

        /** @var Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        return $result->setHeader('Content-Type', 'text/html; charset=UTF-8', true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setContents($block->toHtml());
    }
}

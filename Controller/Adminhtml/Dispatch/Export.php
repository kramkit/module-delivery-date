<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Adminhtml\Dispatch;

use KramKit\DeliveryDate\Model\Calendar\Export as CalendarExport;
use KramKit\DeliveryDate\Model\Dispatch;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_DeliveryDate::export';

    public function __construct(
        Action\Context $context,
        private readonly RawFactory $raw,
        private readonly Dispatch $dispatch,
        private readonly CalendarExport $calendar,
        private readonly StoreManagerInterface $stores
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('Magento_Sales::actions_view')
            && $this->_authorization->isAllowed('KramKit_DeliveryDate::dispatch');
    }

    public function execute()
    {
        try {
            $day = $this->dispatch->day(
                (int)$this->getRequest()->getParam('store'),
                (string)$this->getRequest()->getParam('date'),
                false
            );
            $host = parse_url($this->stores->getDefaultStoreView()->getBaseUrl(), PHP_URL_HOST);
            return $this->raw->create()
                ->setHeader('Content-Type', 'text/calendar; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="deliveries-' . $day['date'] . '.ics"', true)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setContents($this->calendar->content($day['orders'], $host ?: 'store.local'));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
    }
}

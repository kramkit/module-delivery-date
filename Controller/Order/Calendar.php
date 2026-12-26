<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Order;

use KramKit\DeliveryDate\Model\Calendar\ShopperAccess;
use KramKit\DeliveryDate\Model\Calendar\ShopperExport;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;

class Calendar implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly ShopperAccess $access,
        private readonly ShopperExport $calendar,
        private readonly ResultFactory $results
    ) {
    }

    public function execute(): Raw
    {
        $result = $this->results->create(ResultFactory::TYPE_RAW)
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true);

        $order = $this->access->downloadOrder($this->request->getParam('order_id'));
        $content = $order ? $this->calendar->content($order) : null;
        if ($content === null) {
            return $result->setHttpResponseCode(404)->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setContents('');
        }

        return $result->setHeader('Content-Type', 'text/calendar; charset=UTF-8', true)
            ->setHeader('Content-Disposition', 'attachment; filename="delivery.ics"', true)
            ->setContents($content);
    }
}

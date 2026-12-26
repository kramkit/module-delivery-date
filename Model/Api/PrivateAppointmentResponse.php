<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Response;
use Magento\Webapi\Controller\Rest;

class PrivateAppointmentResponse
{
    public function __construct(private readonly Request $request)
    {
    }

    public function afterDispatch(Rest $subject, Response $response): Response
    {
        if (preg_match(
            '#^/V1/orders/mine/[^/]+/kramkit-delivery-appointment(?:/options)?/?$#iD',
            (string)$this->request->getPathInfo()
        )) {
            $response->setHeader('Cache-Control', 'private, no-store', true);
        }
        return $response;
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\CustomerDeliveryDateInterface;
use KramKit\DeliveryDate\Api\Data\DeliveryDateOptionsInterface;
use KramKit\DeliveryDate\Api\GuestDeliveryDateInterface;
use Magento\Framework\Webapi\Rest\Response;

class PrivateOptionsResponse
{
    public function __construct(private readonly Response $response)
    {
    }

    public function afterGet(
        CustomerDeliveryDateInterface|GuestDeliveryDateInterface $subject,
        DeliveryDateOptionsInterface $options
    ): DeliveryDateOptionsInterface {
        $this->response->setHeader('Cache-Control', 'private, no-store', true);
        return $options;
    }
}

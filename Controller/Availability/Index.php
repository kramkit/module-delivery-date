<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Availability;

use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Config;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;

class Index implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Validator $formKey,
        private readonly JsonFactory $json,
        private readonly Session $session,
        private readonly Config $config,
        private readonly Booking $booking,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Json
    {
        $result = $this->json->create();
        $result->setHeader('Cache-Control', 'private, no-store', true);
        if (!$this->formKey->validate($this->request)) {
            return $result->setHttpResponseCode(403)->setData([
                'error' => true, 'message' => (string)__('Reload checkout to refresh your session.'),
            ]);
        }

        try {
            $quote = $this->session->getQuote();
            $storeId = (int)$quote->getStoreId();
            $method = $this->request->getParam('method');
            if (!$quote->getId() || !$quote->getIsActive() || $quote->isVirtual() || $quote->getIsMultiShipping()
                || !is_string($method) || strlen($method) > 255 || !$this->config->eligible($storeId, $method)
            ) {
                return $result->setData(['enabled' => false]);
            }
            $country = $this->request->getParam('country');
            $postcode = $this->request->getParam('postcode');
            $data = $this->booking->options(
                $quote, $method,
                is_string($country) ? substr($country, 0, 2) : null,
                is_string($postcode) ? substr($postcode, 0, 64) : null,
                includeSelection: false
            );
            unset($data['selection']);
            return $result->setData($data);
        } catch (\Exception $error) {
            $this->logger->error('Delivery availability lookup failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(503)->setData([
                'error' => true, 'message' => (string)__('Delivery dates could not be loaded. Please try again.'),
            ]);
        }
    }
}

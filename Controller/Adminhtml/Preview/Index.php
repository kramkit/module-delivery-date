<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Adminhtml\Preview;

use KramKit\DeliveryDate\Model\Preview\CalendarPreview;
use KramKit\DeliveryDate\Model\Preview\Stores;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;

class Index extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_DeliveryDate::config';

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $json,
        private readonly Stores $stores,
        private readonly CalendarPreview $preview
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'no-store', true);
        try {
            $scope = $this->getRequest()->getQuery('editing_scope');
            $scopeId = $this->id($this->getRequest()->getQuery('editing_scope_id'));
            $storeId = $this->id($this->getRequest()->getPostValue('preview_store'));
            $fields = $this->getRequest()->getPostValue('fields', []);
            $sample = $this->getRequest()->getPostValue('sample', []);
            if (!is_string($scope) || !is_array($fields) || !is_array($sample)
                || !isset($this->stores->options($scope, $scopeId)[$storeId])
            ) {
                throw new LocalizedException(__('Choose a store view within the current configuration scope.'));
            }

            return $result->setData($this->preview->execute($scope, $scopeId, $storeId, $fields, sample: $sample));
        } catch (LocalizedException $exception) {
            return $result->setHttpResponseCode(422)->setData(['message' => $exception->getMessage()]);
        }
    }

    private function id(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($id === false) {
            throw new LocalizedException(__('Choose a valid configuration scope and store view.'));
        }

        return $id;
    }
}

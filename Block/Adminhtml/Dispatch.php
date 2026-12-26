<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block\Adminhtml;

use KramKit\DeliveryDate\Model\Dispatch as Schedule;
use Magento\Backend\Block\Template;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class Dispatch extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Schedule $schedule,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function day(): array
    {
        try {
            return $this->schedule->day(
                (int)$this->getRequest()->getParam('store'),
                (string)$this->getRequest()->getParam('date'),
                true,
                (int)$this->getRequest()->getParam('dd_page', 1)
            );
        } catch (LocalizedException $exception) {
            return ['error' => $exception->getMessage()];
        }
    }

    public function canExport(): bool
    {
        return $this->_authorization->isAllowed('KramKit_DeliveryDate::export');
    }

    public function canPlan(): bool
    {
        return $this->_authorization->isAllowed('Magento_Sales::actions_view')
            && $this->_authorization->isAllowed('KramKit_DeliveryDate::dispatch')
            && $this->_authorization->isAllowed('KramKit_DeliveryDate::reschedule');
    }

    /** @return array<string, Phrase> */
    public function reminderLabels(): array
    {
        return [
            'help' => __('Help requested'),
            'resolved' => __('Contacted'),
            'confirmed' => __('Confirmed'),
            'unanswered' => __('Awaiting reply'),
            'pending' => __('Queued'),
            'sending' => __('Sending'),
            'failed' => __('Send failed'),
            'uncertain' => __('Send uncertain'),
            'skipped' => __('Send skipped'),
            'none' => __('No reminder recorded'),
            'unknown' => __('Unknown reminder status'),
        ];
    }
}

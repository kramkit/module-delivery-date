<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Reminder;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\Result\LayoutFactory;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly LayoutFactory $layouts,
        private readonly RawFactory $results,
        private readonly InlineInterface $inlineTranslation,
        private readonly StateInterface $translationState
    ) {
    }

    public function execute(): Raw
    {
        // Render only this handle. Theme result plugins can otherwise add scripts for asynchronous CSS loading.
        $this->translationState->suspend();
        try {
            $content = $this->layouts->create()->getLayout()->getOutput();
            $this->inlineTranslation->processResponseBody($content);
        } finally {
            $this->translationState->resume();
        }

        return $this->results->create()
            ->setHeader('Content-Type', 'text/html; charset=UTF-8', true)
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setHeader('X-Frame-Options', 'DENY', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true)
            ->setContents($content);
    }
}

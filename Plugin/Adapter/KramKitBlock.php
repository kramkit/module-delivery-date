<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Plugin\Adapter;

use KramKit\DeliveryDate\Model\Adapter\Choice;
use KramKit\DeliveryDate\Model\Adapter\KramKitInput;
use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Config;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\Template;

class KramKitBlock
{
    public function __construct(
        private readonly Booking $booking,
        private readonly Choice $choice,
        private readonly KramKitInput $input,
        private readonly Config $config
    ) {
    }

    public function afterPart(Template $subject, string $html, string $name): string
    {
        if ($name === 'form' && $this->config->enabled((int)$subject->quote()->getStoreId())) {
            $url = $subject->getViewFileUrl('KramKit_DeliveryDate::js/checkout-keys.js');
            return $html . '<script defer src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"></script>';
        }
        if ($name !== 'questions') {
            return $html;
        }
        return $html . $this->render($subject);
    }

    public function afterChallenge(Template $subject, string $html, bool $order): string
    {
        if (!$order) {
            return $html;
        }
        $payment = (string)$subject->quote()->getPayment()->getMethod();
        if (empty($subject->getData('state')['methods'][$payment]['before_order'])) {
            return $html;
        }
        return $this->render($subject) . $html;
    }

    private function render(Template $subject): string
    {
        $quote = $subject->quote();
        if ($quote->isVirtual() || $quote->getIsMultiShipping()) {
            return '';
        }
        $method = (string)$quote->getShippingAddress()->getShippingMethod();
        $error = '';
        try {
            $options = $this->booking->options($quote, $method);
        } catch (LocalizedException $exception) {
            $options = ['enabled' => true, 'required' => false, 'allowNote' => false, 'days' => []];
            $error = $exception->getMessage();
        }
        if (!$options['enabled']) {
            return '';
        }

        $labels = $this->choice->labels($options['days']);
        $selection = $options['selection'] ?? [];
        $selected = Choice::value($selection['date'] ?? '', $selection['slot'] ?? '');
        $note = $selection['note'] ?? '';
        try {
            $posted = $this->input->read($method);
            if ($posted && ($posted['choice'] === '' || isset($labels[$posted['choice']]))) {
                $selected = $posted['choice'];
                $note = mb_check_encoding($posted['note'], 'UTF-8') ? mb_substr($posted['note'], 0, 250, 'UTF-8') : '';
            }
        } catch (LocalizedException) {
            // Replaced shipping methods receive their own current options.
        }

        $block = $subject->getLayout()->createBlock(Template::class);
        $block->setTemplate('KramKit_DeliveryDate::adapter/kramkit.phtml')->addData([
            'options' => $options,
            'labels' => $labels,
            'selected' => $selected,
            'method' => $method,
            'note' => $note,
            'error' => $error,
        ]);
        return $block->toHtml();
    }
}

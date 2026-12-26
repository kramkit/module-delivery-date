<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Magewire;

use Hyva\Checkout\Model\Magewire\Component\EvaluationInterface;
use Hyva\Checkout\Model\Magewire\Component\EvaluationResultFactory;
use Hyva\Checkout\Model\Magewire\Component\EvaluationResultInterface;
use KramKit\DeliveryDate\Model\Adapter\Choice;
use KramKit\DeliveryDate\Model\Booking;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magewirephp\Magewire\Component;

// The conditional declaration keeps Magento's class scanner independent of optional checkout packages.
if (class_exists(Component::class) && interface_exists(EvaluationInterface::class)) {
    class DeliveryDate extends Component implements EvaluationInterface
    {
        public string $method = '';
        public string $choice = '';
        public string $note = '';
        public string $message = '';
        public string $error = '';

        protected $listeners = [
            'shipping_method_selected' => 'refreshOptions',
            'shipping_address_activated' => 'refreshOptions',
            'shipping_address_saved' => 'refreshOptions',
        ];

        protected array $uncallables = ['getOptions', 'evaluateCompletion'];

        private ?array $options = null;

        public function __construct(
            private readonly Session $session,
            private readonly CartRepositoryInterface $carts,
            private readonly Booking $booking,
            private readonly Choice $labels
        ) {
        }

        public function mount(): void
        {
            $this->refreshOptions();
        }

        public function refreshOptions(): void
        {
            $quote = $this->currentQuote();
            $this->method = (string)$quote->getShippingAddress()->getShippingMethod();
            $this->options = $this->readOptions($quote);
            $selection = $this->options['selection'] ?? [];
            $this->choice = Choice::value($selection['date'] ?? '', $selection['slot'] ?? '');
            $this->note = $selection['note'] ?? '';
            $this->message = '';
            $this->error = '';
        }

        public function getOptions(): array
        {
            return $this->options ??= $this->readOptions($this->currentQuote());
        }

        public function save(): void
        {
            $this->message = '';
            $this->error = '';
            try {
                $quote = $this->currentQuote();
                $method = (string)$quote->getShippingAddress()->getShippingMethod();
                if ($this->method !== $method) {
                    $this->refreshOptions();
                    throw new LocalizedException(__('Delivery options changed. Choose a delivery date again.'));
                }
                [$date, $slot] = Choice::split($this->choice);
                $this->booking->choose($quote, $method, $date, $slot, $this->note);
                $this->carts->save($quote);
                $this->booking->holdSaved($quote, $method);
                $this->options = $this->readOptions($quote);
                $this->note = $this->options['selection']['note'] ?? '';
                $this->message = (string)($date === '' ? __('Delivery selection cleared.') : __('Delivery selection saved.'));
            } catch (LocalizedException $exception) {
                $this->error = $exception->getMessage();
            }
        }

        public function evaluateCompletion(EvaluationResultFactory $resultFactory): EvaluationResultInterface
        {
            $options = $this->getOptions();
            if (isset($options['error'])) {
                return $resultFactory->createErrorMessage($options['error']);
            }
            if (!empty($options['required']) && empty($options['selection'])) {
                return $resultFactory->createErrorMessage((string)__('Choose and save an available delivery date.'));
            }
            return $resultFactory->createSuccess();
        }

        private function currentQuote(): Quote
        {
            $quote = $this->session->getQuote();
            if (!$quote->getId() || !$quote->getIsActive()) {
                return $quote;
            }
            return $this->carts->getActive((int)$quote->getId(), [(int)$quote->getStoreId()]);
        }

        private function readOptions(Quote $quote): array
        {
            try {
                $options = $this->booking->options($quote, (string)$quote->getShippingAddress()->getShippingMethod());
                $options['labels'] = $this->labels->labels($options['days'] ?? []);
                return $options;
            } catch (LocalizedException $exception) {
                return ['enabled' => true, 'error' => $exception->getMessage(), 'labels' => []];
            }
        }
    }
}

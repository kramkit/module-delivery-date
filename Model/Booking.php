<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Hold\Manager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;

class Booking
{
    public function __construct(
        private readonly Config $config,
        private readonly Availability $availability,
        private readonly Draft $draft,
        private readonly Manager $holds
    ) {
    }

    public function options(
        Quote $quote,
        string $method,
        ?string $country = null,
        ?string $postcode = null,
        bool $includeSelection = true
    ): array {
        $storeId = (int)$quote->getStoreId();
        if (!$this->applicable($quote, $method)) {
            return [
                'enabled' => false, 'required' => false, 'allowNote' => false,
                'timezone' => '', 'days' => [], 'selection' => null,
            ];
        }
        $schedule = $this->schedule($quote, $method, $country, $postcode);
        $days = $this->availability->days(
            $storeId, $schedule, workload: $this->config->workload($storeId)?->forQuote($quote),
            excludeQuoteId: (int)$quote->getId() ?: null
        );
        $selection = null;
        try {
            $current = $includeSelection ? $this->draft->read($quote, $method) : null;
        } catch (LocalizedException) {
            $current = null;
        }
        foreach ($days as &$day) {
            $day['slots'] = array_map(static fn (array $slot): array => ['id' => $slot['id']], $day['slots']);
            if ($current && $current->date === $day['date']
                && in_array($current->slot, array_column($day['slots'], 'id'), true)
            ) {
                $selection = [
                    'method' => $method, 'date' => $current->date, 'slot' => $current->slot, 'note' => $current->note,
                    'hold_seconds' => $this->holds->remaining($quote, $method, $current),
                ];
            }
        }
        unset($day);
        return [
            'enabled' => true, 'required' => $this->config->required($storeId),
            'allowNote' => $this->config->allowNote($storeId), 'timezone' => $this->config->timezone($storeId)->getName(),
            'days' => $days, 'selection' => $selection,
        ];
    }

    public function choose(
        Quote $quote,
        string $method,
        string $date,
        string $slot,
        string $note = '',
        ?string $country = null,
        ?string $postcode = null,
        bool $reserveUnderLock = false
    ): void {
        $storeId = (int)$quote->getStoreId();
        if (!$this->applicable($quote, $method)) {
            throw new LocalizedException(__('Choose a shipping method that supports scheduled delivery.'));
        }
        $choice = Selection::fromInput(
            $date, $slot, $note, $this->config->required($storeId), $this->config->allowNote($storeId)
        );
        if ($choice) {
            $this->validateChoice($quote, $method, $choice, $country, $postcode, $reserveUnderLock);
        } elseif ($reserveUnderLock) {
            $this->holds->release($quote);
        }
        $this->draft->save($quote, $method, $choice);
    }

    /** The native shipping service can reject a rate after the draft has been validated. */
    public function holdSaved(Quote $quote, string $method): int
    {
        $store = (int)$quote->getStoreId();
        if (!$this->config->enabled($store) || !$this->config->holdMinutes($store)) {
            return 0;
        }
        if (!$this->applicable($quote, $method) || !$quote->getData(Draft::FIELD)
            || $method !== (string)$quote->getShippingAddress()->getShippingMethod()
        ) {
            $this->holds->release($quote);
            return 0;
        }
        $choice = $this->draft->read($quote, $method);
        if (!$choice) {
            $this->holds->release($quote);
            return 0;
        }
        return $this->holds->guard(
            $store, $choice->date, fn (): int => $this->validateChoice($quote, $method, $choice, null, null, true)
        );
    }

    private function validateChoice(
        Quote $quote,
        string $method,
        Selection $choice,
        ?string $country,
        ?string $postcode,
        bool $reserve
    ): int {
        $storeId = (int)$quote->getStoreId();
        $schedule = $this->schedule($quote, $method, $country, $postcode);
        $load = $this->config->workload($storeId)?->forQuote($quote);
        $this->availability->assertAvailable(
            $storeId, $schedule, $choice->date, $choice->slot,
            workload: $load, excludeQuoteId: (int)$quote->getId() ?: null
        );
        return $reserve ? $this->holds->record($quote, $choice, $schedule, $load) : 0;
    }

    private function applicable(Quote $quote, string $method): bool
    {
        return !$quote->isVirtual() && !$quote->getIsMultiShipping()
            && $this->config->eligible((int)$quote->getStoreId(), $method);
    }

    private function schedule(Quote $quote, string $method, ?string $country, ?string $postcode): Schedule
    {
        $address = $quote->getShippingAddress();
        return $this->config->schedule(
            (int)$quote->getStoreId(), $method,
            $country ?? (string)$address->getCountryId(),
            $postcode ?? (string)$address->getPostcode(),
            $this->config->physicalSkus($quote->getAllItems()),
            (int)$quote->getCustomerGroupId()
        );
    }
}

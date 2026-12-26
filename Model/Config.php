<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use DateTimeZone;
use KramKit\DeliveryDate\Model\Calendar\ServicePlan;
use KramKit\DeliveryDate\Model\Load\Policy;
use Magento\Sales\Model\Order;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const PREFIX = 'kramkit_deliverydate/general/';

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly TimezoneInterface $clock,
        private readonly Fleet $fleet
    ) {
    }

    public function enabled(int $storeId): bool
    {
        return $this->flag($storeId, 'enabled');
    }

    public function required(int $storeId): bool
    {
        return $this->flag($storeId, 'required');
    }

    public function allowNote(int $storeId): bool
    {
        return $this->flag($storeId, 'allow_note');
    }

    /** @return list<string> */
    public function methods(int $storeId): array
    {
        $codes = trim($this->value($storeId, 'methods'));
        return $codes === '' ? [] : array_map('trim', explode(',', $codes));
    }

    public function eligible(int $storeId, string $method): bool
    {
        if ($method === '' || !$this->enabled($storeId)) {
            return false;
        }
        $methods = $this->methods($storeId);
        return !$methods || in_array($method, $methods, true);
    }

    public function timezone(int $storeId): DateTimeZone
    {
        return new DateTimeZone($this->clock->getConfigTimezone(ScopeInterface::SCOPE_STORE, $storeId));
    }

    public function operation(int $storeId, string $name): string
    {
        return trim((string)$this->config->getValue(
            'kramkit_deliverydate/operations/' . $name,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    public function owner(int $storeId): int
    {
        return $this->fleet->owner($storeId);
    }

    public function holdMinutes(int $storeId): int
    {
        return Config\HoldMinutes::parse($this->config->getValue(
            'kramkit_deliverydate/operations/hold_minutes',
            ScopeInterface::SCOPE_STORE,
            $this->owner($storeId)
        )) ?? 0;
    }

    /** @return list<string> */
    public function physicalSkus(array $items): array
    {
        $skus = [];
        foreach ($items as $item) {
            if (!$item->getIsVirtual() && !$item->isDeleted()) {
                $skus[] = (string)$item->getSku();
            }
        }
        return array_values(array_unique($skus));
    }

    public function workload(int $storeId): ?Workload
    {
        $owner = $this->owner($storeId);
        $limits = $this->operation($owner, 'load_limits');
        if ($limits === '') {
            return null;
        }
        try {
            $policy = new Policy($limits, $this->operation($owner, 'handling_times'), $this->unit($owner));
            return new Workload($policy, $this->unit($storeId));
        } catch (\InvalidArgumentException $error) {
            throw new LocalizedException(__('Delivery capacity is temporarily unavailable. Contact the store.'), $error);
        }
    }

    public function unit(int $storeId): string
    {
        return (string)$this->config->getValue('general/locale/weight_unit', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function forOrder(Order $order): Schedule
    {
        $address = $order->getShippingAddress();
        return $this->schedule(
            (int)$order->getStoreId(), (string)$order->getShippingMethod(),
            (string)$address?->getCountryId(), (string)$address?->getPostcode(),
            $this->physicalSkus($order->getAllItems()), (int)$order->getCustomerGroupId()
        );
    }

    public function schedule(
        int $storeId,
        string $method = '',
        string $country = '',
        string $postcode = '',
        array $skus = [],
        int $groupId = 0
    ): Schedule {
        $owner = $this->owner($storeId);
        $values = [];
        foreach (['weekdays', 'blackouts', 'special_dates', 'slots', 'lead_days', 'horizon', 'cutoff', 'day_limit', 'weekday_limits'] as $field) {
            $values[$field] = $this->value($owner, $field);
        }
        try {
            $calendar = Schedule::fromArray($values);
            if ($method === '') {
                return $calendar;
            }
            $rules = [];
            foreach (ServicePlan::FIELDS as $field) {
                $rules[$field] = $this->operation($storeId, $field);
            }
            return ServicePlan::resolve($calendar, $rules, $method, $country, $postcode, $skus, $groupId);
        } catch (\InvalidArgumentException $exception) {
            throw new LocalizedException(
                __('Delivery scheduling is temporarily unavailable. Please contact the store.'),
                $exception
            );
        }
    }

    private function flag(int $storeId, string $key): bool
    {
        return $this->config->isSetFlag(self::PREFIX . $key, ScopeInterface::SCOPE_STORE, $storeId);
    }

    private function value(int $storeId, string $key): string
    {
        return (string)$this->config->getValue(self::PREFIX . $key, ScopeInterface::SCOPE_STORE, $storeId);
    }
}

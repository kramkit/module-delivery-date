<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Config;

use KramKit\DeliveryDate\Model\Calendar\Rules;
use KramKit\DeliveryDate\Model\Calendar\ServiceRules;
use KramKit\DeliveryDate\Model\Load\Policy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Operations
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function validate(array $fields, ?string $store): void
    {
        foreach ($fields as $field => $posted) {
            if (!empty($posted['inherit'])) {
                continue;
            }
            $raw = $posted['value'] ?? '';
            if (!is_scalar($raw)) {
                throw new LocalizedException(__('Enter one value per delivery setting.'));
            }
            $value = trim((string)$raw);
            if ($field === 'routes' || $field === 'products') {
                try {
                    new Rules($field === 'routes' ? $value : '', $field === 'products' ? $value : '');
                } catch (\InvalidArgumentException $e) {
                    throw new LocalizedException(__('Check the delivery rules. %1', $e->getMessage()));
                }
            } elseif ($field === 'group_schedules' || $field === 'item_schedules') {
                try {
                    new ServiceRules($field === 'group_schedules' ? $value : '', $field === 'item_schedules' ? $value : '');
                } catch (\InvalidArgumentException $e) {
                    throw new LocalizedException(__('Check delivery eligibility. %1', $e->getMessage()), $e);
                }
            } elseif ($field === 'load_limits' || $field === 'handling_times') {
                try {
                    new Policy($field === 'load_limits' ? $value : '', $field === 'handling_times' ? $value : '');
                } catch (\InvalidArgumentException $e) {
                    throw new LocalizedException(__('Check the delivery capacity rules. %1', $e->getMessage()), $e);
                }
            } elseif ($field === 'fleet' && $value !== '') {
                $this->validateOwner($value, $store);
            } elseif ($field === 'deadline' && (!ctype_digit($value) || (int)$value > 720)) {
                throw new LocalizedException(__('Enter a change deadline from 0 to 720 hours.'));
            } elseif ($field === 'hold_minutes' && HoldMinutes::parse($raw) === null) {
                throw new LocalizedException(__('Enter a whole number from 0 to 30 minutes for checkout holds. Use 0 to disable.'));
            } elseif (in_array($field, ['notify', 'customer_changes'], true) && !in_array($value, ['0', '1'], true)) {
                throw new LocalizedException(__('Choose Yes or No for each delivery setting.'));
            } elseif ($field === 'reminders' && !in_array($raw, ['0', '1', 0, 1], true)) {
                throw new LocalizedException(__('Choose Yes or No for delivery reminders.'));
            } elseif ($field === 'reminder_days' && (
                (!is_int($raw) && !is_string($raw)) || !preg_match('/\A[1-7]\z/', (string)$raw)
            )) {
                throw new LocalizedException(__('Enter 1 to 7 calendar days for delivery reminders.'));
            } elseif ($field === 'reminder_time' && (
                !is_string($raw) || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $raw)
            )) {
                throw new LocalizedException(__('Enter a reminder send time in 24-hour HH:MM format.'));
            } elseif ($field === 'estimate_method' && $value !== ''
                && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*_[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $value)
            ) {
                throw new LocalizedException(__('Enter a shipping method code, such as flatrate_flatrate.'));
            }
        }
    }

    private function validateOwner(string $code, ?string $store): void
    {
        $views = $this->stores->getStores(false, true);
        if (!$store || !isset($views[$store], $views[$code]) || $code === $store) {
            throw new LocalizedException(__('Select a different existing calendar owner or clear the field.'));
        }
        $path = 'kramkit_deliverydate/operations/fleet';
        $timezone = 'general/locale/timezone';
        if ($this->config->getValue($timezone, 'store', $store) !== $this->config->getValue($timezone, 'store', $code)
            || trim((string)$this->config->getValue($path, 'store', $code)) !== ''
        ) {
            throw new LocalizedException(__('Select an independent calendar owner in the same time zone.'));
        }
        foreach ($views as $view) {
            if (trim((string)$this->config->getValue($path, 'store', $view->getCode())) === $store) {
                throw new LocalizedException(__('Move dependent store views before changing this calendar owner.'));
            }
        }
    }
}

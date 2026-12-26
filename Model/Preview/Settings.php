<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Preview;

use KramKit\DeliveryDate\Model\Calendar\ServicePlan;
use Magento\Config\Model\Config\Loader;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Settings
{
    private const SECTION = 'kramkit_deliverydate';
    private const WORKLOAD = ['load_limits', 'handling_times'];
    private const FIELDS = [
        'enabled', 'weekdays', 'blackouts', 'slots', 'lead_days', 'horizon', 'cutoff', 'day_limit', 'special_dates', 'weekday_limits',
        ...self::WORKLOAD,
    ];

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores,
        private readonly SettingChecker $checker,
        private readonly Loader $loader
    ) {
    }

    /**
     * @return array{saved: array<string, string>, proposed: array<string, string>, overrides: list<string>}
     */
    public function resolve(string $scope, int $storeId, array $submitted, array $fields = self::FIELDS): array
    {
        $store = $this->stores->getStore($storeId);
        $website = $this->stores->getWebsite($store->getWebsiteId());
        $locations = [
            'stores' => [$storeId, $store->getCode()],
            'websites' => [(int)$website->getId(), $website->getCode()],
            'default' => [0, null],
        ];

        $saved = $proposed = $overrides = $descendants = [];
        foreach ($locations as $type => [$id]) {
            if ($type === $scope) {
                break;
            }

            if ($submitted !== []) {
                $descendants[$type] = $this->loader->getConfigByPath(self::SECTION, $type, $id, false);
            }
        }

        foreach ($fields as $field) {
            $group = in_array($field, [...self::WORKLOAD, ...ServicePlan::FIELDS], true) ? 'operations' : 'general';
            $path = self::SECTION . '/' . $group . '/' . $field;
            $saved[$field] = $proposed[$field] = (string)$this->config->getValue($path, 'stores', $storeId);
            if (!isset($submitted[$field]) || $this->checker->isReadOnly($path, $scope, $locations[$scope][1])) {
                continue;
            }

            foreach ($descendants as $type => $configured) {
                if (array_key_exists($path, $configured)
                    || $this->checker->isReadOnly($path, $type, $locations[$type][1])
                ) {
                    $overrides[] = $field;
                    continue 2;
                }
            }

            $posted = $submitted[$field];
            if (!is_array($posted)) {
                throw new LocalizedException(__('Reload the configuration page and try the preview again.'));
            }
            if ($scope !== 'default' && ($posted['inherit'] ?? '') === '1') {
                $value = $scope === 'stores'
                    ? $this->config->getValue($path, 'websites', $locations['websites'][0])
                    : $this->config->getValue($path, 'default');
            } else {
                $value = $posted['value'] ?? null;
                if (!is_string($value) || strlen($value) > 65535) {
                    throw new LocalizedException(__('Check the configuration field values and try again.'));
                }
            }

            $proposed[$field] = (string)$value;
        }

        return ['saved' => $saved, 'proposed' => $proposed, 'overrides' => $overrides];
    }
}

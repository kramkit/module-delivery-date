<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Plugin;

use KramKit\DeliveryDate\Model\Config\Validator;
use KramKit\DeliveryDate\Model\Config\Operations;
use KramKit\DeliveryDate\Model\Preview\Settings as PreviewSettings;
use Magento\Framework\Exception\LocalizedException;
use Magento\Config\Model\Config;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\ScopeResolverPool;
use Magento\Store\Model\ScopeTypeNormalizer;
use Magento\Store\Model\StoreManagerInterface;

class ValidateConfig
{
    private const FIELDS = ['enabled', 'required', 'allow_note', 'methods', 'weekdays', 'blackouts', 'slots', 'lead_days', 'horizon', 'cutoff', 'day_limit', 'special_dates', 'weekday_limits'];
    private const PREFIX = 'kramkit_deliverydate/general/';

    public function __construct(
        private readonly Validator $validator,
        private readonly ReinitableConfigInterface $config,
        private readonly ScopeResolverPool $resolvers,
        private readonly ScopeTypeNormalizer $normalizer,
        private readonly StoreManagerInterface $stores,
        private readonly SettingChecker $checker,
        private readonly Operations $operations,
        private readonly PreviewSettings $preview
    ) {
    }

    public function beforeSave(Config $subject): void
    {
        $groups = $subject->getGroups();
        if ($subject->getSection() !== 'kramkit_deliverydate') {
            return;
        }
        [$type, $identifier] = $this->scope($subject);
        $scope = $this->resolvers->get($type)->getScope($identifier);
        $scopeType = $this->normalizer->normalize($scope->getScopeType());
        $scopeCode = $scope->getCode();
        $this->config->reinit();
        if (isset($groups['operations']['fields'])) {
            $this->operations->validate($groups['operations']['fields'], $scopeType === 'stores' ? $scopeCode : null);
        }
        if (!isset($groups['general']['fields'])) {
            return;
        }
        $fields = $groups['general']['fields'];
        $values = [];
        foreach (self::FIELDS as $field) {
            $path = self::PREFIX . $field;
            $posted = $fields[$field] ?? null;
            if (is_array($posted) && !$this->checker->isReadOnly($path, $scopeType, $scopeCode)) {
                if (!empty($posted['inherit'])) {
                    $value = $this->inheritedValue($path, $scopeType, $scope->getId());
                } else {
                    $value = $posted['value'] ?? null;
                    if (in_array($field, ['special_dates', 'weekday_limits'], true) && !is_string($value)) {
                        throw new LocalizedException(__('Enter special dates and weekday limits as text.'));
                    }
                }
            } else {
                $value = $this->config->getValue($path, $scopeType, $scopeCode);
            }
            if (is_array($value)) {
                unset($value['__empty']);
                $value = implode(',', $value);
            }
            $values[$field] = (string)($value ?? '');
        }
        $this->validator->validate($values);
        if ($scopeType !== 'stores') {
            $this->validateChildren($scopeType, (int)$scope->getId(), array_intersect_key($values, $fields));
        }
    }

    /** A parent change can activate overlaps in a child view with its own timetable. */
    private function validateChildren(string $scope, int $scopeId, array $values): void
    {
        $submitted = array_map(static fn (string $value): array => ['value' => $value], $values);
        foreach ($this->stores->getStores() as $view) {
            if ($scope === 'websites' && (int)$view->getWebsiteId() !== $scopeId) {
                continue;
            }
            $resolved = $this->preview->resolve($scope, (int)$view->getId(), $submitted, self::FIELDS);
            if ($resolved['proposed'] === $resolved['saved']) {
                continue;
            }
            try {
                $this->validator->validate($resolved['proposed']);
            } catch (LocalizedException $error) {
                throw new LocalizedException(
                    __('Review the inherited schedule for store view %1. %2', $view->getCode(), $error->getMessage()),
                    $error
                );
            }
        }
    }

    private function scope(Config $subject): array
    {
        $type = $subject->getScope();
        if (!$type) {
            if ($subject->getStore()) {
                return ['stores', $subject->getStore()];
            }
            if ($subject->getWebsite()) {
                return ['websites', $subject->getWebsite()];
            }
            return ['default', null];
        }
        return [$type, $subject->getScopeId() ?? $subject->getScopeCode() ?? $subject->getStore() ?? $subject->getWebsite()];
    }

    private function inheritedValue(string $path, string $scope, mixed $id): mixed
    {
        if ($scope === 'stores') {
            $websiteId = (int)$this->stores->getStore($id)->getWebsiteId();
            return $this->config->getValue($path, 'websites', $websiteId);
        }
        return $this->config->getValue($path, 'default');
    }
}

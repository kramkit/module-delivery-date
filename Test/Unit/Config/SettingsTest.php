<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Config;

use KramKit\DeliveryDate\Model\Config\Settings;
use KramKit\DeliveryDate\Model\Config\Validator;
use KramKit\DeliveryDate\Plugin\ValidateConfig;
use Magento\Config\Model\Config;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\ScopeInterface;
use Magento\Framework\App\ScopeResolverInterface;
use Magento\Framework\App\ScopeResolverPool;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeTypeNormalizer;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    private function values(): array
    {
        return [
            'enabled' => '1', 'required' => '0', 'allow_note' => '1', 'methods' => 'flatrate_flatrate',
            'weekdays' => '1,2,3,4,5', 'blackouts' => '', 'slots' => '', 'lead_days' => '1',
            'horizon' => '21', 'cutoff' => '', 'day_limit' => '0', 'special_dates' => '', 'weekday_limits' => '',
        ];
    }

    public function testSerializesWeekdays(): void
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        $settings = new Settings($context, $this->createStub(Registry::class), $this->createStub(ScopeConfigInterface::class), $this->createStub(TypeListInterface::class));
        $settings->addData(['field' => 'weekdays', 'value' => ['1', '2', '3']]);
        $settings->beforeSave();
        self::assertSame('1,2,3', $settings->getValue());
    }

    public function testRejectsMalformedMethod(): void
    {
        $this->expectException(LocalizedException::class);
        (new Validator())->validate(array_replace($this->values(), ['methods' => 'flatrate_flatrate,invalid']));
    }

    public function testRejectsInvalidSchedule(): void
    {
        $this->expectException(LocalizedException::class);
        (new Validator())->validate(array_replace($this->values(), ['horizon' => '91']));
    }

    public function testRejectsDuplicateSpecialDates(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Special Dates');
        (new Validator())->validate(array_replace($this->values(), [
            'special_dates' => "2027-01-09|2|date-only\n2027-01-09||09:00-12:00",
        ]));
    }

    public function testPreflightChecksInheritedWebsiteValuesBeforeSave(): void
    {
        $fields = [];
        foreach ($this->values() as $key => $value) {
            $fields[$key] = ['value' => $value];
        }
        $fields['horizon'] = ['inherit' => '1'];
        $subject = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        $subject->setData(['section' => 'kramkit_deliverydate', 'groups' => ['general' => ['fields' => $fields]], 'store' => 'shop']);
        $scope = $this->createStub(ScopeInterface::class);
        $scope->method('getScopeType')->willReturn('store');
        $scope->method('getCode')->willReturn('shop');
        $scope->method('getId')->willReturn(2);
        $resolver = $this->createStub(ScopeResolverInterface::class);
        $resolver->method('getScope')->willReturn($scope);
        $config = $this->createStub(ReinitableConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static function ($path, $scopeType, $scopeId) {
            TestCase::assertSame('kramkit_deliverydate/general/horizon', $path);
            TestCase::assertSame('websites', $scopeType);
            TestCase::assertSame(4, $scopeId);
            return '91';
        });
        $stores = $this->createStub(StoreManagerInterface::class);
        $store = $this->createStub(\Magento\Store\Api\Data\StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(4);
        $stores->method('getStore')->willReturn($store);
        $plugin = new ValidateConfig(
            new Validator(), $config, new ScopeResolverPool(['stores' => $resolver]), new ScopeTypeNormalizer(),
            $stores, $this->createStub(SettingChecker::class),
            $this->createStub(\KramKit\DeliveryDate\Model\Config\Operations::class),
            $this->createStub(\KramKit\DeliveryDate\Model\Preview\Settings::class)
        );
        $this->expectException(LocalizedException::class);
        $plugin->beforeSave($subject);
    }

    public function testWebsiteChangeChecksOnlyAffectedViewsBeforeOpeningAWeekday(): void
    {
        $subject = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        $fields = ['weekdays' => ['value' => ['1', '6']]];
        $subject->setData([
            'section' => 'kramkit_deliverydate', 'website' => 'regional',
            'groups' => ['general' => ['fields' => $fields]],
        ]);
        $scope = $this->createStub(ScopeInterface::class);
        $scope->method('getScopeType')->willReturn('website');
        $scope->method('getCode')->willReturn('regional');
        $scope->method('getId')->willReturn(7);
        $resolver = $this->createStub(ScopeResolverInterface::class);
        $resolver->method('getScope')->willReturn($scope);
        $config = $this->createStub(ReinitableConfigInterface::class);
        $config->method('getValue')->willReturnCallback(fn ($path) => $this->values()[basename($path)]);
        $stores = $this->createStub(StoreManagerInterface::class);
        $unrelated = $this->createStub(\Magento\Store\Api\Data\StoreInterface::class);
        $unrelated->method('getWebsiteId')->willReturn(4);
        $affected = $this->createStub(\Magento\Store\Api\Data\StoreInterface::class);
        $affected->method('getWebsiteId')->willReturn(7);
        $affected->method('getId')->willReturn(13);
        $affected->method('getCode')->willReturn('coastal');
        $stores->method('getStores')->willReturn([$unrelated, $affected]);
        $preview = $this->createMock(\KramKit\DeliveryDate\Model\Preview\Settings::class);
        $saved = ['slots' => "09:00-12:00|1|6\n11:00-14:00|1|6"] + $this->values();
        $preview->expects(self::once())->method('resolve')
            ->with('websites', 13, ['weekdays' => ['value' => '1,6']], array_keys($this->values()))
            ->willReturn(['saved' => $saved, 'proposed' => ['weekdays' => '1,6'] + $saved]);
        $plugin = new ValidateConfig(
            new Validator(), $config, new ScopeResolverPool(['websites' => $resolver]), new ScopeTypeNormalizer(),
            $stores, $this->createStub(SettingChecker::class),
            $this->createStub(\KramKit\DeliveryDate\Model\Config\Operations::class), $preview
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('coastal');
        $plugin->beforeSave($subject);
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Preview;

use KramKit\DeliveryDate\Model\Preview\Settings;
use Magento\Config\Model\Config\Loader;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    private const PREFIX = 'kramkit_deliverydate/general/';

    public function testScopedDraftReadsParentEvenWhenCurrentStoreHasASavedOverride(): void
    {
        $reader = $this->createStub(ScopeConfigInterface::class);
        $reader->method('getValue')->willReturnMap([
            [self::PREFIX . 'lead_days', 'stores', 7, '1'],
            [self::PREFIX . 'lead_days', 'websites', 2, '3'],
            [self::PREFIX . 'horizon', 'stores', 7, '34'],
            [self::PREFIX . 'blackouts', 'stores', 7, '2027-01-12'],
            [self::PREFIX . 'special_dates', 'stores', 7, '2027-01-09||date-only'],
            [self::PREFIX . 'special_dates', 'websites', 2, '2027-01-09|4|date-only'],
        ]);

        $checker = $this->createStub(SettingChecker::class);
        $checker->method('isReadOnly')->willReturn(false);
        $loader = $this->createMock(Loader::class);
        $loader->expects(self::never())->method('getConfigByPath');
        $settings = new Settings($reader, $this->stores(), $checker, $loader);

        $actual = $settings->resolve('stores', 7, [
            'lead_days' => ['inherit' => '1', 'value' => '1'],
            'horizon' => ['value' => '2'],
            'blackouts' => ['value' => ''],
            'special_dates' => ['inherit' => '1'],
        ], ['lead_days', 'horizon', 'blackouts', 'special_dates']);

        self::assertSame([
            'lead_days' => '1', 'horizon' => '34', 'blackouts' => '2027-01-12', 'special_dates' => '2027-01-09||date-only',
        ], $actual['saved']);
        self::assertSame([
            'lead_days' => '3', 'horizon' => '2', 'blackouts' => '', 'special_dates' => '2027-01-09|4|date-only',
        ], $actual['proposed']);
        self::assertSame([], $actual['overrides']);
    }

    public function testGlobalDraftRetainsExplicitBlankStoreValuesAndDeployedWebsiteValues(): void
    {
        $reader = $this->createStub(ScopeConfigInterface::class);
        $reader->method('getValue')->willReturnMap([
            [self::PREFIX . 'slots', 'stores', 7, ''],
            [self::PREFIX . 'day_limit', 'stores', 7, '15'],
            [self::PREFIX . 'horizon', 'stores', 7, '14'],
            [self::PREFIX . 'cutoff', 'stores', 7, '08:00'],
        ]);
        $checker = $this->createStub(SettingChecker::class);
        $checker->method('isReadOnly')->willReturnCallback(
            static fn (string $path, string $scope, ?string $code): bool =>
                ($scope === 'websites' && $code === 'japan' && $path === self::PREFIX . 'day_limit') ||
                ($scope === 'default' && $path === self::PREFIX . 'cutoff')
        );
        $loader = $this->createMock(Loader::class);
        $loader->expects(self::exactly(2))->method('getConfigByPath')->willReturnMap([
            ['kramkit_deliverydate', 'stores', 7, false, [self::PREFIX . 'slots' => '']],
            ['kramkit_deliverydate', 'websites', 2, false, []],
        ]);
        $settings = new Settings($reader, $this->stores(), $checker, $loader);

        $actual = $settings->resolve('default', 7, [
            'slots' => ['value' => '10:00-12:00'],
            'day_limit' => ['value' => '20'],
            'horizon' => ['value' => '7'],
            'cutoff' => ['value' => '11:00'],
        ], ['slots', 'day_limit', 'horizon', 'cutoff']);

        self::assertSame(['slots' => '', 'day_limit' => '15', 'horizon' => '7', 'cutoff' => '08:00'], $actual['proposed']);
        self::assertSame(['slots', 'day_limit'], $actual['overrides']);
    }

    public function testVehicleRulesRespectTheirOwnScopeAndGroup(): void
    {
        $path = 'kramkit_deliverydate/operations/load_limits';
        $reader = $this->createStub(ScopeConfigInterface::class);
        $reader->method('getValue')->willReturnMap([
            [$path, 'stores', 7, 'day|4|30'],
            [$path, 'websites', 2, 'day|20|100'],
        ]);
        $settings = new Settings(
            $reader, $this->stores(), $this->createStub(SettingChecker::class), $this->createStub(Loader::class)
        );
        $actual = $settings->resolve('stores', 7, ['load_limits' => ['inherit' => '1']], ['load_limits']);
        self::assertSame('day|4|30', $actual['saved']['load_limits']);
        self::assertSame('day|20|100', $actual['proposed']['load_limits']);
    }

    private function stores(): StoreManagerInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getCode')->willReturn('tokyo');
        $store->method('getWebsiteId')->willReturn(2);
        $website = $this->createStub(Website::class);
        $website->method('getId')->willReturn(2);
        $website->method('getCode')->willReturn('japan');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $stores->method('getWebsite')->willReturn($website);

        return $stores;
    }
}

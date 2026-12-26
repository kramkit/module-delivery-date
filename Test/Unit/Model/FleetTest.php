<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use KramKit\DeliveryDate\Model\Fleet;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class FleetTest extends TestCase
{
    public function testOwnerAndMemberResolveToOnePoolWithIndependentStoresExcluded(): void
    {
        $fleet = $this->fleet([2 => 'hub', 3 => 'hub']);
        self::assertSame(1, $fleet->owner(2));
        self::assertSame([1, 2, 3], $fleet->members(2));
        self::assertSame($fleet->members(2), $fleet->members(1));
        self::assertSame([4], $fleet->members(4));
    }

    public function testRejectsChain(): void
    {
        $this->expectException(LocalizedException::class);
        $this->fleet([2 => 'hub', 1 => 'remote'])->owner(2);
    }

    public function testRejectsIncompatibleClock(): void
    {
        $this->expectException(LocalizedException::class);
        $this->fleet([2 => 'hub'], [2 => 'Asia/Tokyo'])->owner(2);
    }

    private function fleet(array $owners, array $zones = []): Fleet
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static fn ($path, $scope, $id) =>
            $path === 'general/locale/timezone' ? ($zones[$id] ?? 'UTC') : ($owners[$id] ?? ''));
        $views = $byCode = [];
        foreach ([1 => 'hub', 2 => 'one', 3 => 'two', 4 => 'remote'] as $id => $code) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $store->method('getCode')->willReturn($code);
            $views[$id] = $byCode[$code] = $store;
        }
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStore')->willReturnCallback(static fn ($id) => $views[$id] ?? $byCode[$id]);
        $manager->method('getStores')->willReturn($views);
        return new Fleet($config, $manager);
    }
}

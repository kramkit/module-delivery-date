<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Preview;

use KramKit\DeliveryDate\Model\Preview\Stores;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;

final class StoresTest extends TestCase
{
    public function testOffersOnlyStoreViewsWithinScopeAndDefaultsToWebsiteDefault(): void
    {
        $osaka = $this->store(2, 5, 'osaka', 'Osaka');
        $tokyo = $this->store(3, 5, 'tokyo', 'Tokyo');
        $singapore = $this->store(4, 6, 'singapore', 'Singapore');
        $website = $this->createStub(Website::class);
        $website->method('getDefaultStore')->willReturn($tokyo);
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getWebsite')->willReturnMap([[5, $website]]);
        $manager->method('getStore')->willReturnMap([[2, $osaka]]);
        $manager->method('getDefaultStoreView')->willReturn($singapore);
        $manager->method('getStores')->willReturn([2 => $osaka, 3 => $tokyo, 4 => $singapore]);
        $stores = new Stores($manager);

        self::assertSame([4 => 'Singapore (singapore)', 2 => 'Osaka (osaka)', 3 => 'Tokyo (tokyo)'], $stores->options('default', 0));
        self::assertSame([3 => 'Tokyo (tokyo)', 2 => 'Osaka (osaka)'], $stores->options('websites', 5));
        self::assertSame([2 => 'Osaka'], $stores->options('stores', 2));
    }

    private function store(int $id, int $websiteId, string $code, string $name): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getWebsiteId')->willReturn($websiteId);
        $store->method('getCode')->willReturn($code);
        $store->method('getName')->willReturn($name);

        return $store;
    }
}

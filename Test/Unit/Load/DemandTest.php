<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Load;

use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Load\Demand;
use KramKit\DeliveryDate\Model\Load\Policy;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order\Item as OrderItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class DemandTest extends TestCase
{
    public function testQuoteOrderAndProductShareDemandWithFractionalQuantities(): void
    {
        $policy = new Policy('', "*|8\nWIDGET|3\nSUBSCRIPTION|70");
        $deleted = $this->quoteItem('WIDGET', '100.0000', 1);
        $deleted->isDeleted(true);
        $quote = Demand::fromQuote([
            $this->quoteItem('WIDGET', '0.1000', '0.2500'),
            $this->quoteItem('WIDGET', 0.1, 0.25),
            $this->quoteItem('SUBSCRIPTION', 500, 1, ['product_type' => 'virtual']),
            $deleted,
        ], $policy);
        $order = Demand::fromOrder([
            $this->orderItem('WIDGET', '0.1000', '0.2500'),
            $this->orderItem('WIDGET', '0.1000', '0.2500'),
            $this->orderItem('SUBSCRIPTION', 500, 1, ['is_virtual' => '1']),
        ], $policy);

        self::assertEquals(new Demand(50_000_000_000, 10), $quote);
        self::assertEquals($quote, $order);
        self::assertEquals($quote, Demand::forProduct('WIDGET', 0.1, $policy, 'kgs', '0.5'));
        self::assertEquals(new Demand(), Demand::fromQuote([$deleted], $policy));
        self::assertEquals(new Demand(), Demand::fromOrder([], $policy));
    }

    public function testTogetherShipmentUsesParentWeightAndSkuOnce(): void
    {
        $policy = new Policy('', "*|5\nDESK-MAPLE|4\nDESK-COMPONENT|99");
        $parent = $this->quoteItem('DESK-MAPLE', '15.0000', 2, ['product_type' => 'configurable']);
        $child = $this->quoteItem('DESK-COMPONENT', '15.0000', 1);
        $child->setParentItem($parent);
        $orderParent = $this->orderItem('DESK-MAPLE', '15.0000', '2.0000', ['product_type' => 'configurable']);
        $orderChild = $this->orderItem('DESK-COMPONENT', '15.0000', '2.0000');
        $orderChild->setParentItem($orderParent);

        self::assertEquals(new Demand(30 * Demand::MASS_SCALE, 13), Demand::fromQuote([$child, $parent], $policy));
        self::assertEquals(new Demand(30 * Demand::MASS_SCALE, 13), Demand::fromOrder([$orderChild, $orderParent], $policy));
    }

    public function testSeparateBundleUsesShipmentWeightAndChildHandlingWithUnpersistedItems(): void
    {
        $policy = new Policy('', "*|5\nTABLE-SET|100\nSIDE|7\nASSEMBLY|60");
        $parent = $this->quoteItem('TABLE-SET', 20.1, '2.2500', ['product_type' => 'bundle'], true);
        $child = $this->quoteItem('SIDE', 5, '1.2500');
        $child->setParentItem($parent);
        $virtualChild = $this->quoteItem('ASSEMBLY', 0, 1, ['is_virtual' => true]);
        $virtualChild->setParentItem($parent);
        $orderParent = $this->orderItem('TABLE-SET', '20.1000', '2.2500', [
            'product_type' => 'bundle',
            'product_options' => ['shipment_type' => AbstractType::SHIPMENT_SEPARATELY],
        ]);
        $orderChild = $this->orderItem('SIDE', '5.0000', '2.8125');
        $orderChild->setParentItem($orderParent);
        $orderVirtual = $this->orderItem('ASSEMBLY', 0, '2.2500', ['is_virtual' => true]);
        $orderVirtual->setParentItem($orderParent);

        self::assertNull($orderParent->getId());
        self::assertNull($orderChild->getParentItemId());
        $expected = new Demand(45_225_000_000_000, 25);
        self::assertEquals($expected, Demand::fromQuote([$child, $parent, $virtualChild], $policy));
        self::assertEquals($expected, Demand::fromOrder([$orderChild, $orderVirtual, $orderParent], $policy));
    }

    public function testSeparateOrderItemCanResolveItsParentById(): void
    {
        $policy = new Policy('', "*|1\nPART|2");
        $parent = $this->orderItem('SET', 9, 2, [
            'item_id' => 45,
            'product_type' => 'bundle',
            'product_options' => ['shipment_type' => AbstractType::SHIPMENT_SEPARATELY],
        ]);
        $child = $this->orderItem('PART', 6, 3, ['item_id' => 46, 'parent_item_id' => 45]);

        self::assertEquals(new Demand(18 * Demand::MASS_SCALE, 7), Demand::fromOrder([$child, $parent], $policy));
    }

    public function testUsesFractionalQuantityAndAllowsBothStoreWeightUnits(): void
    {
        $policy = new Policy('', 'ROPE|3', 'lbs');
        self::assertEquals(new Demand(4_536, 1), Demand::forProduct('ROPE', '0.0001', $policy, 'lbs', '0.0001'));
        self::assertEquals(
            Demand::forProduct('ROPE', '0.4536', $policy, 'kgs', '0.5'),
            new Demand(226_800_000_000, 2)
        );
        self::assertEquals(Demand::forProduct('ROPE', null, $policy), new Demand(0, 3));
    }

    public function testRejectsMissingParent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Demand::fromOrder([$this->orderItem('PART', 6, 3, ['parent_item_id' => 45])], new Policy('', ''));
    }

    public function testRejectsAParentReferenceOutsideTheOrderItemList(): void
    {
        $part = $this->orderItem('PART', 6, 3);
        $part->setParentItem($this->orderItem('SET', 9, 2));

        $this->expectException(InvalidArgumentException::class);
        Demand::fromOrder([$part], new Policy('', ''));
    }

    #[DataProvider('invalidAmounts')]
    public function testRejectsInvalidOrOverflowingAmounts(string|int|float $weight, string|int|float $qty): void
    {
        $this->expectException(InvalidArgumentException::class);
        Demand::forProduct('BOX', $weight, new Policy('', ''), 'kgs', $qty);
    }

    public static function invalidAmounts(): iterable
    {
        yield [-1, 1];
        yield [1, '-0.25'];
        yield [INF, 1];
        yield [1, 'unknown'];
        yield [9_223_373, 1];
        yield [99_999_999, 99_999_999];
    }

    private function quoteItem(
        string $sku,
        string|int|float $weight,
        string|int|float $qty,
        array $data = [],
        bool $separate = false
    ): QuoteItem {
        $product = (new ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $product->setData([
            'type_id' => $data['product_type'] ?? 'simple',
            'shipment_type' => $separate ? AbstractType::SHIPMENT_SEPARATELY : null,
        ]);
        $item = (new ReflectionClass(QuoteItem::class))->newInstanceWithoutConstructor();
        $item->setIdFieldName('item_id')->setData(
            $data + ['sku' => $sku, 'weight' => $weight, 'qty' => $qty, 'product' => $product]
        );
        return $item;
    }

    private function orderItem(
        string $sku,
        string|int|float $weight,
        string|int|float $qty,
        array $data = []
    ): OrderItem {
        $item = (new ReflectionClass(OrderItem::class))->newInstanceWithoutConstructor();
        $item->setIdFieldName('item_id')->setData($data + ['sku' => $sku, 'weight' => $weight, 'qty_ordered' => $qty]);
        return $item;
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Packing;

use KramKit\DeliveryDate\Model\PackingSheet;
use Magento\Backend\Block\Template;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class PackingSheetTest extends TestCase
{
    public function testUsesOutstandingMagentoQuantitiesAndGiftSafeFields(): void
    {
        $order = $this->order();
        $order->setItems([
            $this->item('TABLE', [
                'name' => 'Café table', 'qty_ordered' => 5.5, 'qty_shipped' => 1.25,
                'qty_canceled' => 0.5, 'qty_refunded' => 1, 'price' => 123.75,
                'product_options' => ['gift_message' => 'Private gift message'],
            ]),
            $this->item('COMPLETED', ['qty_shipped' => 2]),
            $this->item('VIRTUAL', ['is_virtual' => true]),
            $this->item('LOCKED', ['locked_do_ship' => true]),
        ]);
        self::assertSame([
            'number' => '000000084',
            'store' => 7,
            'date' => '2028-04-22',
            'window' => '13:00-14:00',
            'timezone' => 'Europe/Paris',
            'note' => "Courtyard entrance\nRing twice.",
            'items' => [['sku' => 'TABLE', 'name' => 'Café table', 'quantity' => '2.75']],
        ], (new PackingSheet())->forOrder($order));
    }

    public function testUsesNativeCompositeShippingRowsAndSkipsDuplicateChild(): void
    {
        $configurable = $this->item('COAT-BLUE', ['product_type' => 'configurable']);
        $variant = $this->item('COAT-BLUE-M')->setParentItem($configurable);
        $bundle = $this->item('BUNDLE', [
            'product_type' => 'bundle', 'product_options' => ['shipment_type' => AbstractType::SHIPMENT_SEPARATELY],
        ]);
        $component = $this->item('CUP', ['qty_ordered' => 6, 'qty_shipped' => 1])->setParentItem($bundle);
        $order = $this->order();
        $order->setItems([$configurable, $variant, $bundle, $component]);

        self::assertSame([
            ['sku' => 'COAT-BLUE', 'name' => 'COAT-BLUE', 'quantity' => '2'],
            ['sku' => 'CUP', 'name' => 'CUP', 'quantity' => '5'],
        ], (new PackingSheet())->forOrder($order)['items']);
    }

    #[DataProvider('ineligibleOrders')]
    public function testRejectsIneligibleOrders(array $changes): void
    {
        $order = $this->order();
        $order->addData($changes);
        $this->expectException(LocalizedException::class);
        (new PackingSheet())->forOrder($order);
    }

    public static function ineligibleOrders(): iterable
    {
        yield 'unscheduled' => [['kramkit_delivery_date' => null]];
        yield 'canceled' => [['state' => Order::STATE_CANCELED]];
        yield 'virtual' => [['is_virtual' => true]];
    }

    public function testPrintTemplateEscapesNotesAndProductData(): void
    {
        $order = $this->order();
        $order->setData('kramkit_delivery_note', "Side door\n<em>Ring twice</em>");
        $order->setItems([$this->item('COAT<&', ['name' => '<b>Blue coat</b>'])]);
        $sheet = (new PackingSheet())->forOrder($order);
        $block = $this->createStub(Template::class);
        $block->method('getData')->willReturnMap([['sheet', null, $sheet], ['lang', null, 'en-US']]);
        $block->method('getUrl')->willReturn('https://admin.example.test/kramkit_deliverydate/dispatch/index/');
        $block->method('getViewFileUrl')->willReturn('https://admin.example.test/static/packing');
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $this->createStub(InlineInterface::class));
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/adminhtml/templates/packing.phtml';
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringContainsString('000000084', $html);
        self::assertStringContainsString('Europe/Paris', $html);
        self::assertStringContainsString('COAT&lt;&amp;', $html);
        self::assertStringContainsString('&lt;b&gt;Blue coat&lt;/b&gt;', $html);
        self::assertStringContainsString("Side door\n&lt;em&gt;Ring twice&lt;/em&gt;", $html);
        self::assertStringNotContainsString('<em>Ring twice</em>', $html);
    }

    private function order(): Order
    {
        $order = (new ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->setData([
            'increment_id' => '000000084', 'store_id' => 7, 'state' => Order::STATE_PROCESSING,
            'kramkit_delivery_date' => '2028-04-22', 'kramkit_delivery_slot' => '13:00-14:00',
            'kramkit_delivery_timezone' => 'Europe/Paris', 'kramkit_delivery_note' => "Courtyard entrance\nRing twice.",
            'grand_total' => 456.78, 'customer_email' => 'gift@example.test',
        ]);
        return $order;
    }

    private function item(string $sku, array $data = []): Item
    {
        $item = (new ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        $item->setData($data + [
            'sku' => $sku, 'name' => $sku, 'product_type' => 'simple',
            'qty_ordered' => 2, 'qty_shipped' => 0, 'qty_refunded' => 0, 'qty_canceled' => 0,
        ]);
        return $item;
    }
}

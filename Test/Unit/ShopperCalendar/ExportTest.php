<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\ShopperCalendar;

use KramKit\DeliveryDate\Model\Calendar\ShopperExport;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportTest extends TestCase
{
    public function testDateOnlyEventDoesNotIncludePrivateOrderData(): void
    {
        $order = $this->order('2028-01-02', '', 'Europe/Paris');
        $order->setIncrementId('PRIVATE-ORDER-REFERENCE')->setCustomerEmail('shopper@example.test')
            ->setCustomerFirstname('PRIVATE-SHOPPER')->setData('kramkit_delivery_note', 'PRIVATE-DELIVERY-NOTE');
        $content = $this->export()->content($order);
        self::assertStringContainsString("DTSTART;VALUE=DATE:20280102\r\nDTEND;VALUE=DATE:20280103\r\n", $content);
        self::assertStringContainsString("SUMMARY:Delivery\r\nCLASS:PRIVATE\r\n", $content);
        self::assertStringNotContainsString('PRIVATE-', $content);
        self::assertStringNotContainsString('shopper@example.test', $content);
        self::assertStringNotContainsString('Europe/Paris', $content);
        self::assertStringNotContainsString('838383', $content);
        self::assertSame(1, substr_count($content, 'BEGIN:VEVENT'));
    }

    public function testTimedEventUsesRecordedZoneAndStableIdentityAfterRescheduling(): void
    {
        $order = $this->order('2028-03-26', '09:00-12:00', 'Europe/Paris');
        $export = $this->export();
        $original = $export->content($order);
        self::assertStringContainsString("DTSTART:20280326T070000Z\r\nDTEND:20280326T100000Z\r\n", $original);
        self::assertStringContainsString("SEQUENCE:0\r\n", $original);

        $order->setData('kramkit_delivery_date', '2028-03-27')->setData('kramkit_delivery_revision', 1);
        $updated = $export->content($order);
        self::assertStringContainsString("DTSTART:20280327T070000Z\r\nDTEND:20280327T100000Z\r\n", $updated);
        self::assertStringContainsString("SEQUENCE:1\r\n", $updated);
        preg_match('/^UID:[0-9a-f]{64}/m', $original, $uid);
        self::assertNotEmpty($uid);
        self::assertStringContainsString($uid[0], $updated);
    }

    #[DataProvider('invalidAppointments')]
    public function testUnusableAppointmentsCannotGenerateAFile(string $date, string $window, string $zone): void
    {
        self::assertNull($this->export()->content($this->order($date, $window, $zone)));
    }

    public static function invalidAppointments(): iterable
    {
        yield 'missing date' => ['', '', 'UTC'];
        yield 'impossible date' => ['2028-02-30', '', 'UTC'];
        yield 'malformed window' => ['2028-03-26', '09:00', 'UTC'];
        yield 'reversed window' => ['2028-03-26', '12:00-09:00', 'UTC'];
        yield 'bad time' => ['2028-03-26', '24:00-24:30', 'UTC'];
        yield 'invalid zone' => ['2028-03-26', '09:00-12:00', 'Invalid/Timezone'];
        yield 'daylight-saving gap' => ['2028-03-26', '02:30-03:30', 'Europe/Paris'];
    }

    public function testCanceledOrderCannotGenerateAFile(): void
    {
        $order = $this->order('2028-01-02', '', 'UTC')->setState(Order::STATE_CANCELED);
        self::assertNull($this->export()->content($order));
    }

    private function order(string $date, string $window, string $zone): Order
    {
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        return $order->setId(838383)->setData('kramkit_delivery_date', $date)
            ->setData('kramkit_delivery_slot', $window)->setData('kramkit_delivery_timezone', $zone);
    }

    private function export(): ShopperExport
    {
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(static fn (string $value): string => hash('sha256', $value));
        return new ShopperExport($encryptor);
    }
}

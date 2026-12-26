<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use DateTimeZone;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Draft;
use KramKit\DeliveryDate\Model\Selection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DraftTest extends TestCase
{
    private const METHOD = 'local_standard';

    public function testClearingOptionalDraftRemovesNoteAndDate(): void
    {
        [$draft, $quote] = $this->fixture();
        $choice = $draft->read($quote, self::METHOD);
        self::assertSame('Café', $choice->note);
        self::assertSame('2028-04-01', $choice->date);
        $draft->save($quote, self::METHOD, null);
        self::assertNull($quote->getData('kramkit_delivery_selection'));
        self::assertNull($draft->read($quote, self::METHOD));
    }

    #[DataProvider('changedContext')]
    public function testStaleSelectionsNeverSilentlyCarryOver(int $store, string $method, string $zone, bool $notes): void
    {
        [$draft, $quote] = $this->fixture($zone, $notes);
        $quote->setData('store_id', $store);
        $this->expectException(LocalizedException::class);
        $draft->read($quote, $method);
    }

    public static function changedContext(): iterable
    {
        yield 'store changed' => [8, self::METHOD, 'Europe/Paris', true];
        yield 'method changed' => [7, 'local_express', 'Europe/Paris', true];
        yield 'timezone changed' => [7, self::METHOD, 'America/New_York', true];
        yield 'notes disabled' => [7, self::METHOD, 'Europe/Paris', false];
    }

    private function fixture(string $zone = 'Europe/Paris', bool $notes = true): array
    {
        $quote = (new \ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData('store_id', 7);
        $config = $this->createStub(Config::class);
        $config->method('allowNote')->willReturn($notes);
        $config->method('timezone')->willReturn(new DateTimeZone('Europe/Paris'), new DateTimeZone($zone));
        $config->method('required')->willReturn(false);
        $crypto = $this->createStub(EncryptorInterface::class);
        $crypto->method('encrypt')->willReturnArgument(0);
        $crypto->method('decrypt')->willReturnArgument(0);
        $draft = new Draft($config, $crypto);
        $draft->save($quote, self::METHOD, Selection::fromInput('2028-04-01', '', 'Café', false, true));
        return [$draft, $quote];
    }
}

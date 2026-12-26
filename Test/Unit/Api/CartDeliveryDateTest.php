<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Api;

use KramKit\DeliveryDate\Model\Api\CartDeliveryDate;
use KramKit\DeliveryDate\Model\Api\CartLookup;
use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Draft;
use KramKit\DeliveryDate\Model\Hold\Manager;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\CartMutexInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\ResourceModel\LoadQuoteByIdMutex;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class CartDeliveryDateTest extends TestCase
{
    public function testWritesOnlyTheValidatedDraftUsingTheLockedCartMethod(): void
    {
        $original = $this->quote();
        $locked = $this->lockedQuote();
        $booking = $this->createMock(Booking::class);
        $booking->expects(self::once())->method('choose')
            ->with($locked, 'flatrate_flatrate', '2027-03-01', '', 'Porte côté jardin')
            ->willReturnCallback(static function (Quote $quote): void {
                $quote->setData(Draft::FIELD, 'stored draft');
            });
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('update')->with(
            'test_quote',
            [Draft::FIELD => 'stored draft'],
            ['entity_id = ?' => 47]
        );

        $service = $this->deliveryDate($booking, $locked, $connection);
        self::assertTrue($service->save($original, '2027-03-01', '', 'Porte côté jardin'));
        self::assertSame('stored draft', $original->getData(Draft::FIELD));
    }

    public function testRejectsGuestCartClaimedBeforeTheWriteLock(): void
    {
        $original = $this->quote();
        $claimed = $this->quote();
        $claimed->setData('customer_id', 71);
        $booking = $this->createMock(Booking::class);
        $booking->expects(self::never())->method('choose');
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('update');

        $this->expectException(NoSuchEntityException::class);
        $this->deliveryDate($booking, $claimed, $connection)->save($original, '', '', '');
    }

    public function testInvalidSelectionPreservesExistingDraft(): void
    {
        $original = $this->quote();
        $original->setData(Draft::FIELD, 'existing draft');
        $locked = $this->lockedQuote();
        $booking = $this->createMock(Booking::class);
        $booking->expects(self::once())->method('choose')->willThrowException(
            new LocalizedException(__('That delivery time is no longer available.'))
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('update');

        try {
            $this->deliveryDate($booking, $locked, $connection)->save($original, '2027-03-01', '', '');
            self::fail('An invalid selection was accepted.');
        } catch (InputException $error) {
            self::assertSame('That delivery time is no longer available.', $error->getMessage());
            self::assertSame('existing draft', $original->getData(Draft::FIELD));
        }
    }

    private function quote(): Quote
    {
        $quote = (new ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData(['is_active' => true, 'store_id' => 2]);
        $quote->setId(47);
        return $quote;
    }

    private function lockedQuote(): Quote
    {
        $address = (new ReflectionClass(Address::class))->newInstanceWithoutConstructor();
        $address->setShippingMethod('flatrate_flatrate');
        $quote = $this->createPartialMock(Quote::class, ['getShippingAddress']);
        $quote->setData($this->quote()->getData());
        $quote->expects(self::once())->method('getShippingAddress')->willReturn($address);
        return $quote;
    }

    private function deliveryDate(Booking $booking, Quote $locked, AdapterInterface $connection): CartDeliveryDate
    {
        $cartMutex = $this->createMock(CartMutexInterface::class);
        $cartMutex->expects(self::once())->method('execute')->with(47)->willReturnCallback(
            static fn (int $id, callable $save): ?string => $save()
        );
        $quoteMutex = $this->createMock(LoadQuoteByIdMutex::class);
        $quoteMutex->expects(self::once())->method('execute')->with([47])->willReturnCallback(
            static fn (array $ids, callable $save): ?string => $save([$locked])
        );
        $resource = $this->createStub(QuoteResource::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('test_quote');
        $lookup = new CartLookup(
            $this->createStub(CartRepositoryInterface::class),
            $this->createStub(MaskedQuoteIdToQuoteIdInterface::class),
            $resource
        );

        $holds = $this->createMock(Manager::class);
        $holds->expects(self::once())->method('guard')->willReturnCallback(
            static fn (int $store, string $date, callable $save): ?string => $save()
        );
        return new CartDeliveryDate($booking, $lookup, $cartMutex, $quoteMutex, $resource, $holds);
    }
}

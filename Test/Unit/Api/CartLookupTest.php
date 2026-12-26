<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Api;

use KramKit\DeliveryDate\Model\Api\CartLookup;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class CartLookupTest extends TestCase
{
    private const MASK = '1FXIRwyfHcHCpyXuK5xkE8XZ0FIoPNj6';

    public function testGuestCartUsesNativeMaskAndStoreScopedActiveLookup(): void
    {
        $quote = $this->quote(0, 2, true);
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects(self::once())->method('getActive')->with(47, [2])->willReturn($quote);
        $mask = $this->createMock(MaskedQuoteIdToQuoteIdInterface::class);
        $mask->expects(self::once())->method('execute')->with(self::MASK)->willReturn(47);

        self::assertSame($quote, (new CartLookup($repository, $mask, $this->resource(47)))->masked(self::MASK, 0, 2));
    }

    public function testNumericCartIdCannotBypassMissingMask(): void
    {
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects(self::never())->method('getActive');
        $mask = $this->createMock(MaskedQuoteIdToQuoteIdInterface::class);
        $mask->expects(self::once())->method('execute')->with('47')->willThrowException(
            NoSuchEntityException::singleField('cartId', 47)
        );

        $this->expectExceptionMessage('The cart is unavailable in this store.');
        (new CartLookup($repository, $mask, $this->resource(false)))->masked('47', 0, 2);
    }

    #[DataProvider('foreignCarts')]
    public function testRejectsCartsOutsideOwnershipActivityOrStore(int $owner, int $store, bool $active): void
    {
        $repository = $this->createStub(CartRepositoryInterface::class);
        $repository->method('getActive')->willReturn($this->quote($owner, $store, $active));
        $mask = $this->createStub(MaskedQuoteIdToQuoteIdInterface::class);
        $mask->method('execute')->willReturn(47);

        $this->expectException(NoSuchEntityException::class);
        (new CartLookup($repository, $mask, $this->resource(47)))->masked(self::MASK, 0, 2);
    }

    public static function foreignCarts(): array
    {
        return [[15, 2, true], [0, 3, true], [0, 2, false]];
    }

    public function testCustomerLookupLoadsThePersistedActiveCartInTheRequestedStore(): void
    {
        $quote = $this->quote(9, 2, true);
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects(self::once())->method('getActive')->with(47, [2])->willReturn($quote);
        $mask = $this->createMock(MaskedQuoteIdToQuoteIdInterface::class);
        $mask->expects(self::never())->method('execute');

        self::assertSame($quote, (new CartLookup($repository, $mask, $this->resource(47)))->customer(9, 2));
    }

    public function testGuestLookupRejectsMismatchBeforeRepositoryCanNormalizeStore(): void
    {
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects(self::never())->method('getActive')->willReturn($this->quote(0, 2, true));
        $mask = $this->createStub(MaskedQuoteIdToQuoteIdInterface::class);
        $mask->method('execute')->willReturn(47);

        $this->expectException(NoSuchEntityException::class);
        (new CartLookup($repository, $mask, $this->resource(false)))->masked(self::MASK, 0, 2);
    }

    public function testCustomerLookupRejectsMismatchBeforeRepositoryCanNormalizeStore(): void
    {
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects(self::never())->method('getActive')->willReturn($this->quote(9, 2, true));
        $mask = $this->createStub(MaskedQuoteIdToQuoteIdInterface::class);

        $this->expectException(NoSuchEntityException::class);
        (new CartLookup($repository, $mask, $this->resource(false)))->customer(9, 2);
    }

    private function quote(int $owner, int $store, bool $active): Quote
    {
        $quote = (new ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData(['customer_id' => $owner ?: null, 'store_id' => $store, 'is_active' => $active]);
        return $quote;
    }

    private function resource(int|false $id): QuoteResource
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn($id);
        $resource = $this->createStub(QuoteResource::class);
        $resource->method('getMainTable')->willReturn('test_quote');
        $resource->method('getConnection')->willReturn($connection);
        return $resource;
    }
}

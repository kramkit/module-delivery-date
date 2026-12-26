<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Recovery;

use DateTimeImmutable;
use KramKit\DeliveryDate\Model\Recovery\Request;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    private const POST = [
        'store' => '2', 'date' => '2028-02-28', 'orders' => ['2', '5'],
        'from' => '2028-02-29', 'through' => '2028-03-06',
    ];

    public function testLeapDayAndLastAllowedDayWithStoreLocalTime(): void
    {
        $now = new DateTimeImmutable('2028-02-28 23:30 America/New_York');
        $input = ['prefer_same' => '1', 'orders' => range(1, 25), 'through' => $now->modify('+89 days')->format('Y-m-d')];
        $request = Request::fromPost($input + self::POST);
        $request->validateRange($now);
        self::assertSame(2, $request->store);
        self::assertTrue($request->preferSame);
        self::assertCount(25, $request->orders);
        self::assertFalse(Request::fromPost(self::POST)->preferSame);
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidSelection(array $input): void
    {
        $this->expectException(LocalizedException::class);
        Request::fromPost($input + self::POST)->validateRange(new DateTimeImmutable('2028-02-28 12:00 UTC'));
    }

    public static function invalidInputs(): iterable
    {
        foreach ([[], '7', range(1, 26), [1, '1'], [['3']], ['02'], ['1.0'], ['1e3'], [true], [0],
            ['4294967296'], ['key' => '1']] as $orders) {
            yield [['orders' => $orders]];
        }
        yield [['store' => -1]];
        yield [['store' => []]];
        yield [['prefer_same' => ['1']]];
        yield [['prefer_same' => 'true']];
        yield [['from' => '2028-02-30']];
        yield [['from' => null]];
        yield [['from' => '2028-02-28']];
        yield [['through' => '2028-02-28']];
        yield [['through' => '2028-05-28']];
        yield [['date' => '2028-02-27']];
        yield [['date' => "2028-02-28\n"]];
    }
}

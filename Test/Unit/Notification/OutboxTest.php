<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Notification;

use KramKit\DeliveryDate\Model\Notification\Outbox;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OutboxTest extends TestCase
{
    #[DataProvider('lockedResults')]
    public function testLockedCallbacksCommitExactlyOnceAndPreserveResults(?string $result): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db->method('select')->willReturn($select);
        $db->method('fetchRow')->willReturn(['entity_id' => 9]);
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('rollBack');
        self::assertSame($result, $this->outbox($db)->withOrderLock(9, static function (array $row) use ($result) {
            self::assertSame(9, $row['entity_id']);
            return $result;
        }));
    }

    public static function lockedResults(): iterable
    {
        yield 'change notification' => ['sent'];
        yield 'delivery reminder or reply' => [null];
    }

    public function testClaimChecksThePreviousStateAndAttempt(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('update')->with('prefixed_kramkit_delivery_change', [
            'notice' => 'sending',
            'attempts' => 2,
            'next_attempt' => '2027-03-01 12:30:00',
        ], [
            'change_id = ?' => 12,
            'notice = ?' => 'pending',
            'attempts = ?' => 1,
            '(next_attempt IS NULL OR next_attempt <= ?)' => '2027-03-01 12:00:00',
        ])->willReturn(0);

        self::assertFalse($this->outbox($connection)->claim(12, 1));
    }

    public function testExpiredClaimsBecomeUncertainAndAreNeverRequeued(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('update')->with('prefixed_kramkit_delivery_change', [
            'notice' => 'uncertain',
            'next_attempt' => null,
        ], [
            'notice = ?' => 'sending',
            '(next_attempt IS NULL OR next_attempt <= ?)' => '2027-03-01 12:00:00',
        ])->willReturn(1);

        $this->outbox($connection)->expireClaims();
    }

    #[DataProvider('retryTimes')]
    public function testRetryBacksOffAndStopsAfterFourAttempts(int $attempt, string $state, ?string $when): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('update')->with('prefixed_kramkit_delivery_change', [
            'notice' => $state,
            'next_attempt' => $when,
        ], [
            'change_id = ?' => 12,
            'notice = ?' => 'sending',
            'attempts = ?' => $attempt,
        ])->willReturn(1);

        $this->outbox($connection)->retry(12, $attempt);
    }

    public static function retryTimes(): array
    {
        return [
            [1, 'pending', '2027-03-01 12:05:00'],
            [2, 'pending', '2027-03-01 12:10:00'],
            [3, 'pending', '2027-03-01 12:20:00'],
            [4, 'failed', null],
        ];
    }

    private function outbox(AdapterInterface $connection): Outbox
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturn('prefixed_kramkit_delivery_change');
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime('2027-03-01T12:00:00+00:00'));
        return new Outbox($resource, $clock);
    }
}

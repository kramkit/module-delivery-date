<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Reminder;

use KramKit\DeliveryDate\Model\Fleet;
use KramKit\DeliveryDate\Model\Notification\Outbox;
use KramKit\DeliveryDate\Model\Reminder\Access;
use KramKit\DeliveryDate\Model\Reminder\Code;
use KramKit\DeliveryDate\Model\Reminder\Policy;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessTest extends TestCase
{
    private const INPUT = '01234-56789-ABCDE-FGHJK';
    private const TIME = '2028-03-06 12:00:00';

    #[DataProvider('replyScenarios')]
    public function testOneResponseWithoutOrderWrites(string $scenario, bool $accepted): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $value = Code::normalize(self::INPUT);
        $db->method('fetchRow')->willReturn($scenario === 'used' ? false : [
            'reminder_id' => 12, 'recipient_tag' => Code::recipient($value, 'test@example.test'),
        ]);
        if (!$accepted) {
            $db->expects(self::never())->method('update');
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('The delivery reply could not be accepted.');
        } else {
            $db->expects(self::once())->method('update')->with('kramkit_delivery_reminder', [
                'reply' => 'help', 'replied_at' => self::TIME, 'code_hash' => null,
                'recipient_tag' => null, 'expires_at' => null,
            ], ['reminder_id = ?' => 12, 'code_hash = ?' => Code::digest($value), 'reply IS NULL'])->willReturn(1);
        }
        $this->access($db, $scenario)->reply(
            2, $scenario === 'format' ? '1234' : strtolower(self::INPUT), $scenario === 'choice' ? 'resolved' : 'help'
        );
    }

    public static function replyScenarios(): iterable
    {
        yield ['accepted', true];
        foreach (['used', 'recipient', 'shipped', 'revision', 'choice', 'format', 'missing'] as $case) {
            yield [$case, false];
        }
    }

    #[DataProvider('contactScenarios')]
    public function testFollowUpRequiresCurrentRequestAndFleet(string $scenario): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchRow')->willReturn($scenario === 'closed' ? false : [
            'reminder_id' => 12, 'store_id' => $scenario === 'fleet' ? 7 : 4, 'delivery_date' => '2028-03-08',
        ]);
        if ($scenario === 'accepted') {
            $db->expects(self::once())->method('update')->with('kramkit_delivery_reminder', [
                'reply' => 'resolved', 'resolved_at' => self::TIME, 'resolved_by' => 8,
            ], ['reminder_id = ?' => 12, 'reply = ?' => 'help'])->willReturn(1);
        } else {
            $db->expects(self::never())->method('update');
            $this->expectException(LocalizedException::class);
        }
        $this->access($db, $scenario)->resolve(
            2, $scenario === 'day' ? '2028-03-09' : '2028-03-08', 12, $scenario === 'actor' ? 0 : 8
        );
    }

    public static function contactScenarios(): iterable
    {
        foreach (['accepted', 'actor', 'day', 'fleet', 'canceled', 'closed', 'revision', 'missing'] as $case) {
            yield [$case];
        }
    }

    private function access(AdapterInterface $db, string $scenario): Access
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'forUpdate', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db->method('select')->willReturn($select);
        $db->method('fetchOne')->willReturn($scenario === 'missing' ? false : 19, $scenario === 'shipped');
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn($db);
        $resources->method('getTableName')->willReturnArgument(0);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime(self::TIME . ' UTC'));
        $orders = $this->createStub(Outbox::class);
        $order = [
            'state' => $scenario === 'canceled' ? 'canceled' : 'new',
            'customer_email' => $scenario === 'recipient' ? 'other@example.test' : 'test@example.test',
        ];
        $orders->method('withOrderLock')->willReturnCallback(static fn ($id, $callback) => $callback($order));
        $fleet = $this->createStub(Fleet::class);
        $fleet->method('members')->willReturn([2, 4]);
        $policy = $this->createStub(Policy::class);
        $policy->method('eligible')->willReturn($scenario !== 'revision');
        $policy->method('matches')->willReturn($scenario !== 'revision');
        return new Access($resources, $clock, $orders, $policy, $fleet);
    }
}

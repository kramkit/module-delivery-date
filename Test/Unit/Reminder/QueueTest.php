<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Reminder;

use KramKit\DeliveryDate\Model\Reminder\Code;
use KramKit\DeliveryDate\Model\Reminder\Queue;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueueTest extends TestCase
{
    #[DataProvider('retries')]
    public function testRetryRequiresOriginalClaim(int $attempt, ?string $retry): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('update')->with('shop_kramkit_delivery_reminder', [
            'next_attempt' => $retry,
            'notice' => $retry ? 'pending' : 'failed',
        ], ['reminder_id = ?' => 15, 'attempts = ?' => $attempt, 'notice = ?' => 'sending']);
        $this->queue($db)->retry(['reminder_id' => 15, 'attempts' => $attempt]);
    }

    public static function retries(): iterable
    {
        yield [1, '2028-02-18 10:05:00'];
        yield [2, '2028-02-18 10:10:00'];
        yield [3, '2028-02-18 10:20:00'];
        yield [4, null];
    }

    public function testSentRowContainsOnlyDigestAndRecipientBinding(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $code = Code::normalize(Code::issue());
        $email = 'someone@example.test';
        $db->expects(self::once())->method('update')->with('shop_kramkit_delivery_reminder', [
            'sent_at' => '2028-02-18 10:00:00', 'expires_at' => '2028-02-20 00:00:00',
            'notice' => 'sent', 'next_attempt' => null,
            'code_hash' => Code::digest($code), 'recipient_tag' => Code::recipient($code, $email),
        ], ['reminder_id = ?' => 15, 'attempts = ?' => 1, 'notice = ?' => 'sending']);
        $this->queue($db)->sent(['reminder_id' => 15, 'attempts' => 1], $code, $email, strtotime('2028-02-20 00:00 UTC'));
    }

    private function queue(AdapterInterface $db): Queue
    {
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn($db);
        $resources->method('getTableName')->willReturn('shop_kramkit_delivery_reminder');
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime('2028-02-18 10:00:00 UTC'));
        return new Queue($resources, $clock);
    }
}

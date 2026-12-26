<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Notification;

use KramKit\DeliveryDate\Cron\SendDeliveryChanges;
use KramKit\DeliveryDate\Model\Notification\Mail;
use KramKit\DeliveryDate\Model\Notification\Outbox;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

final class SendDeliveryChangesTest extends TestCase
{
    private const CHANGE = [
        'change_id' => 12,
        'order_id' => 19,
        'revision' => 3,
        'new_date' => '2027-03-01',
        'new_slot' => '09:00-12:00',
        'timezone' => 'Europe/Paris',
        'attempts' => 0,
    ];

    private const ORDER = [
        'store_id' => 2,
        'state' => 'processing',
        'increment_id' => '000000019',
        'customer_email' => 'shopper@example.org',
        'kramkit_delivery_revision' => 3,
        'kramkit_delivery_date' => '2027-03-01',
        'kramkit_delivery_slot' => '09:00-12:00',
        'kramkit_delivery_timezone' => 'Europe/Paris',
    ];

    public function testAnotherWorkerOwnsTheLock(): void
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_delivery_date_notifications', 0)->willReturn(false);
        $lock->expects(self::never())->method('unlock');
        $outbox = $this->createMock(Outbox::class);
        $outbox->expects(self::never())->method('due');

        (new SendDeliveryChanges(
            $outbox,
            $this->createStub(Mail::class),
            $this->createStub(StoreManagerInterface::class),
            $lock,
            new NullLogger()
        ))->execute();
    }

    public function testSendsInTheOrderStoreAndRecordsTheSuccessfulHandoff(): void
    {
        $outbox = $this->claimedOutbox();
        $outbox->expects(self::once())->method('withOrderLock')->with(19)->willReturnCallback(
            static fn (int $order, callable $send): string => $send(self::ORDER)
        );
        $outbox->expects(self::once())->method('hasClaim')->with(12, 1)->willReturn(true);
        $outbox->expects(self::once())->method('finish')->with(12, 1, 'sent');
        $outbox->expects(self::never())->method('retry');
        $store = 1;
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage')->willReturnCallback(static function () use (&$store) {
            self::assertSame(2, $store);
        });

        $this->worker($outbox, $this->mail($transport), $this->storeManager($store))->execute();
        self::assertSame(1, $store);
    }

    #[DataProvider('staleOrders')]
    public function testRechecksCurrentOrderAfterPreparingMail(array $updates, bool $enabled): void
    {
        $outbox = $this->claimedOutbox();
        $outbox->expects(self::once())->method('withOrderLock')->willReturnCallback(
            static fn (int $order, callable $send): string => $send(array_replace(self::ORDER, $updates))
        );
        $outbox->expects(self::once())->method('hasClaim')->with(12, 1)->willReturn(true);
        $outbox->expects(self::once())->method('finish')->with(12, 1, 'skipped');
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('sendMessage');

        $this->worker($outbox, $this->mail($transport, $enabled))->execute();
    }

    public static function staleOrders(): array
    {
        return [
            'superseded' => [['kramkit_delivery_revision' => 4], true],
            'canceled' => [['state' => 'canceled'], true],
            'disabled' => [[], false],
            'recipient changed' => [['customer_email' => 'other@example.org'], true],
        ];
    }

    public function testRetriesOnlyBeforeTransportAndLogsOnlyTheChangeId(): void
    {
        $outbox = $this->claimedOutbox();
        $outbox->expects(self::never())->method('withOrderLock');
        $outbox->expects(self::once())->method('retry')->with(12, 1);
        $outbox->expects(self::never())->method('finish');
        $mail = $this->createMock(Mail::class);
        $mail->method('enabled')->willReturn(true);
        $mail->expects(self::once())->method('prepare')->willThrowException(new RuntimeException('Private details'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'Delivery change email could not be prepared.', ['change_id' => 12]
        );

        $this->worker($outbox, $mail, logger: $logger)->execute();
    }

    public function testUncertainTransportResultIsRecordedWithoutRetry(): void
    {
        $outbox = $this->claimedOutbox();
        $outbox->expects(self::once())->method('withOrderLock')->willReturnCallback(
            static fn (int $order, callable $send): string => $send(self::ORDER)
        );
        $outbox->expects(self::once())->method('hasClaim')->willReturn(true);
        $outbox->expects(self::once())->method('finish')->with(12, 1, 'uncertain');
        $outbox->expects(self::never())->method('retry');
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage')->willThrowException(new RuntimeException('Timeout'));
        $store = 1;

        $this->worker($outbox, $this->mail($transport), $this->storeManager($store))->execute();
        self::assertSame(1, $store);
    }

    private function claimedOutbox(): Outbox&MockObject
    {
        $outbox = $this->createMock(Outbox::class);
        $outbox->expects(self::once())->method('expireClaims');
        $outbox->expects(self::once())->method('due')->willReturn([self::CHANGE]);
        $outbox->expects(self::once())->method('claim')->with(12, 0)->willReturn(true);
        $outbox->expects(self::once())->method('order')->with(19)->willReturn(self::ORDER);
        return $outbox;
    }

    private function mail(TransportInterface $transport, bool $enabled = true): Mail
    {
        $mail = $this->createMock(Mail::class);
        $mail->method('enabled')->willReturn(true, $enabled);
        $mail->expects(self::once())->method('prepare')->with(self::ORDER)->willReturn($transport);
        return $mail;
    }

    private function storeManager(int &$store): StoreManagerInterface
    {
        $previousStore = $this->createStub(StoreInterface::class);
        $previousStore->method('getId')->willReturn($store);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($previousStore);
        $stores->expects(self::exactly(2))->method('setCurrentStore')->willReturnCallback(
            static function (int $storeId) use (&$store): void {
                $store = $storeId;
            }
        );
        return $stores;
    }

    private function worker(
        Outbox $outbox,
        Mail $mail,
        ?StoreManagerInterface $stores = null,
        ?LoggerInterface $logger = null
    ): SendDeliveryChanges {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with('kramkit_delivery_date_notifications');
        return new SendDeliveryChanges(
            $outbox,
            $mail,
            $stores ?? $this->createStub(StoreManagerInterface::class),
            $lock,
            $logger ?? new NullLogger()
        );
    }
}

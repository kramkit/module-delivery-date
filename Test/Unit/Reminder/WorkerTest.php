<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Reminder;

use KramKit\DeliveryDate\Cron\SendReminders;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Utilization;
use KramKit\DeliveryDate\Model\Notification\Mail;
use KramKit\DeliveryDate\Model\Notification\Outbox;
use KramKit\DeliveryDate\Model\Reminder\Code;
use KramKit\DeliveryDate\Model\Reminder\Policy;
use KramKit\DeliveryDate\Model\Reminder\Queue;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class WorkerTest extends TestCase
{
    #[DataProvider('outcomes')]
    public function testOnlyCurrentUnshippedBookingsReachTheTransport(string $scenario, string $expected): void
    {
        $trace = [];
        $claim = [
            'order_id' => 9, 'revision' => 2, 'store_id' => 7, 'reminder_id' => 28,
            'delivery_date' => '2028-02-20', 'attempts' => 1, 'delivery_slot' => null, 'timezone' => 'UTC',
        ];
        $order = [
            'entity_id' => 9, 'increment_id' => '10000066', 'customer_email' => 'shopper@example.test',
            'state' => 'processing', 'store_id' => 7, 'shipping_method' => 'local_standard',
            'kramkit_delivery_revision' => 2, 'kramkit_delivery_date' => '2028-02-20',
            'kramkit_delivery_slot' => null, 'kramkit_delivery_timezone' => 'UTC',
        ];
        $latest = match ($scenario) {
            'revision' => ['kramkit_delivery_revision' => 3] + $order,
            'removed' => null,
            'recipient' => ['customer_email' => 'changed@example.test'] + $order,
            'canceled' => ['state' => 'canceled'] + $order,
            default => $order,
        };
        $config = $this->createStub(Config::class);
        $config->method('eligible')->willReturn(true);
        $config->method('schedule')->willReturn(Schedule::fromArray([
            'weekdays' => '1,2,3,4,5,6,7', 'lead_days' => 0, 'horizon' => 20, 'cutoff' => '',
            'day_limit' => 12, 'blackouts' => '', 'slots' => '',
        ]));
        $config->method('enabled')->willReturn(true);
        $config->method('operation')->willReturnMap([
            [7, 'reminders', '1'], [7, 'reminder_days', '2'], [7, 'reminder_time', '11:00'],
        ]);
        $config->method('timezone')->willReturn(new \DateTimeZone('UTC'));
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime('2028-02-18 11:05 UTC'));
        $store = $this->createStub(Store::class);
        $store->method('isActive')->willReturn(true);
        $store->method('getId')->willReturn(7);
        $store->method('getUrl')->willReturn('https://shop.example.test/kramkitdelivery/reminder/index/');
        $previous = $this->createStub(Store::class);
        $previous->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([7 => $store]);
        $stores->method('getStore')->willReturnCallback(static fn ($id = null) => $id === 7 ? $store : $previous);
        $stores->method('setCurrentStore')->willReturnCallback(static function (int $store) use (&$trace) {
            $trace[] = 'store' . $store;
        });
        $queue = $this->createStub(Queue::class);
        $queue->method('retries')->willReturn([]);
        $queue->method('fresh')->willReturn([$claim]);
        $queue->method('claim')->willReturn($scenario === 'lost' ? null : $claim);
        $queue->method('owns')->willReturn($scenario !== 'expired');
        $queue->method('shipped')->willReturn(false, $scenario === 'shipped');
        $queue->method('finish')->willReturnCallback(static function ($candidate, $state) use (&$trace) {
            $trace[] = $state;
        });
        $queue->method('retry')->willReturnCallback(static function () use (&$trace) {
            $trace[] = 'retry';
        });
        $value = null;
        $queue->method('sent')->willReturnCallback(
            static function ($candidate, $token, $email, $deadline) use (&$trace, &$value) {
                self::assertSame($value, $token);
                self::assertSame('shopper@example.test', $email);
                self::assertSame(strtotime('2028-02-20 00:00 UTC'), $deadline);
                $trace[] = 'sent';
            }
        );
        $orders = $this->createStub(Outbox::class);
        $orders->method('order')->willReturn($order);
        $orders->method('withOrderLock')->willReturnCallback(static fn ($id, $callback) => $callback($latest));
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('sendMessage')->willReturnCallback(static function () use (&$trace, $scenario) {
            $trace[] = 'handoff';
            if ($scenario === 'handoff') {
                throw new RuntimeException('Transport failed');
            }
        });
        $mail = $this->createStub(Mail::class);
        $mail->method('transportEnabled')->willReturn($scenario !== 'disabled');
        $mail->method('reminder')->willReturnCallback(
            static function ($order, $url, $code) use ($scenario, $transport, &$trace, &$value) {
                $trace[] = 'prepare';
                $value = Code::normalize($code);
                self::assertNotNull($value);
                self::assertStringNotContainsString($code, $url);
                if ($scenario === 'prepare') {
                    throw new RuntimeException('Template failed');
                }
                return $transport;
            }
        );
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturn($scenario !== 'busy');
        $lock->expects($scenario === 'busy' ? self::never() : self::once())->method('unlock')->willReturn(true);
        (new SendReminders(
            $stores, $config, new Policy($config, new Utilization()), $queue, $orders, $mail, $lock, $clock, new NullLogger()
        ))->execute();
        self::assertSame($expected, implode(' ', $trace));
    }

    public static function outcomes(): iterable
    {
        yield ['success', 'prepare store7 handoff sent store1'];
        yield ['prepare', 'prepare retry'];
        yield ['handoff', 'prepare store7 handoff store1 uncertain'];
        yield ['disabled', ''];
        yield ['busy', ''];
        yield ['lost', ''];
        yield ['expired', 'prepare'];
        foreach (['revision', 'recipient', 'canceled', 'shipped', 'removed'] as $case) {
            yield [$case, 'prepare skipped'];
        }
    }
}

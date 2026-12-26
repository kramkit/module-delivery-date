<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Recovery;

use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\DayLock;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class DayLockTest extends TestCase
{
    #[DataProvider('scenarios')]
    public function testOrderedMultiDateLocks(string $scenario, array $expected): void
    {
        $trace = [];
        $config = $this->createStub(Config::class);
        $config->method('owner')->willReturn(2);
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturnCallback(
            static function (string $key, int $timeout) use (&$trace, $scenario): bool {
                self::assertStringStartsWith('kramkit_delivery_2_', $key);
                self::assertGreaterThanOrEqual(0, $timeout);
                self::assertLessThanOrEqual(5, $timeout);
                $trace[] = '+' . substr($key, -2);
                return $scenario !== 'busy' || !str_ends_with($key, '-14');
            }
        );
        $locks->method('unlock')->willReturnCallback(static function (string $key) use (&$trace, $scenario): bool {
            $trace[] = '-' . substr($key, -2);
            if ($scenario === 'cleanup' && str_ends_with($key, '-14')) {
                throw new RuntimeException('Release failure');
            }
            return true;
        });
        $guard = new DayLock($config, $locks, new NullLogger());
        try {
            $guard->executeMany(7, ['2027-01-14', '2027-01-12', '2027-01-14'],
                static function () use (&$trace, $scenario): void {
                    $trace[] = 'run';
                    if ($scenario === 'rollback') {
                        throw new RuntimeException('Write failure');
                    }
                }
            );
        } catch (LocalizedException) {
            $trace[] = 'busy';
        } catch (RuntimeException $error) {
            $trace[] = $error->getMessage();
        }
        self::assertSame($expected, $trace);
    }

    public static function scenarios(): iterable
    {
        yield ['ok', ['+12', '+14', 'run', '-14', '-12']];
        yield ['busy', ['+12', '+14', '-12', 'busy']];
        yield ['rollback', ['+12', '+14', 'run', '-14', '-12', 'Write failure']];
        yield ['cleanup', ['+12', '+14', 'run', '-14', '-12']];
    }
}

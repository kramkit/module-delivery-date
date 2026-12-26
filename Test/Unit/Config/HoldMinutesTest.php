<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Config;

use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Config\Operations;
use KramKit\DeliveryDate\Model\Fleet;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HoldMinutesTest extends TestCase
{
    public function testDefaultsAndScope(): void
    {
        $directory = dirname(__DIR__, 3) . '/etc';
        $defaults = simplexml_load_file($directory . '/config.xml')->default->kramkit_deliverydate->operations;
        self::assertSame('0', (string)$defaults->hold_minutes);
        $system = simplexml_load_file($directory . '/adminhtml/system.xml');
        $fields = $system->xpath('/config/system/section[@id="kramkit_deliverydate"]'
            . '/group[@id="operations"]/field[@id="hold_minutes"]');
        self::assertCount(1, $fields);
        foreach (['showInDefault', 'showInWebsite', 'showInStore'] as $scope) {
            self::assertSame('1', (string)$fields[0][$scope]);
        }
    }

    #[DataProvider('validMinutes')]
    public function testValidMinutesUseCalendarOwner(mixed $value, int $expected): void
    {
        $this->validator()->validate(['hold_minutes' => ['value' => $value]], 'shop');
        self::assertSame($expected, $this->config($value)->holdMinutes(12));
    }

    public static function validMinutes(): array
    {
        return [
            'disabled string' => ['0', 0], 'disabled integer' => [0, 0],
            'minimum string' => ['1', 1], 'minimum integer' => [1, 1],
            'intermediate' => ['15', 15], 'maximum string' => ['30', 30], 'maximum integer' => [30, 30],
        ];
    }

    #[DataProvider('invalidMinutes')]
    public function testInvalidMinutesAreDisabledAtRuntime(mixed $value): void
    {
        self::assertSame(0, $this->config($value)->holdMinutes(12));
    }

    #[DataProvider('invalidMinutes')]
    public function testInvalidMinutesCannotBeSaved(mixed $value): void
    {
        $this->expectException(LocalizedException::class);
        $this->validator()->validate(['hold_minutes' => ['value' => $value]], 'shop');
    }

    public static function invalidMinutes(): array
    {
        return [
            'missing' => [null], 'empty' => [''], 'negative' => ['-1'], 'above maximum' => ['31'],
            'decimal string' => ['1.5'], 'float' => [1.0], 'boolean true' => [true], 'boolean false' => [false],
            'array' => [[1]], 'spaces' => [' 1 '], 'trailing newline' => ["1\n"], 'leading zero' => ['01'],
            'positive sign' => ['+1'], 'scientific notation' => ['1e1'], 'overflow' => ['999999999999999999999'],
        ];
    }

    public function testInheritedSettingIgnoresPostedValue(): void
    {
        $this->expectNotToPerformAssertions();
        $this->validator()->validate(['hold_minutes' => ['inherit' => '1', 'value' => 'invalid']], 'shop');
    }

    private function validator(): Operations
    {
        return new Operations($this->createStub(StoreManagerInterface::class), $this->createStub(ScopeConfigInterface::class));
    }

    private function config(mixed $value): Config
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->expects(self::once())->method('getValue')
            ->with('kramkit_deliverydate/operations/hold_minutes', 'store', 4)->willReturn($value);
        $fleet = $this->createMock(Fleet::class);
        $fleet->expects(self::once())->method('owner')->with(12)->willReturn(4);
        return new Config($scope, $this->createStub(TimezoneInterface::class), $fleet);
    }
}

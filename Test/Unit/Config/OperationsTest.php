<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Config;

use KramKit\DeliveryDate\Model\Config\Operations;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OperationsTest extends TestCase
{
    public function testReminderDefaultsAndScope(): void
    {
        $directory = dirname(__DIR__, 3) . '/etc';
        $defaults = simplexml_load_file($directory . '/config.xml')->default->kramkit_deliverydate->operations;
        $system = simplexml_load_file($directory . '/adminhtml/system.xml');
        foreach (['reminders' => '0', 'reminder_days' => '2', 'reminder_time' => '09:00'] as $id => $value) {
            self::assertSame($value, (string)$defaults->$id);
            $fields = $system->xpath('/config/system/section[@id="kramkit_deliverydate"]'
                . '/group[@id="operations"]/field[@id="' . $id . '"]');
            self::assertCount(1, $fields);
            foreach (['showInDefault', 'showInWebsite', 'showInStore'] as $scope) {
                self::assertSame('1', (string)$fields[0][$scope]);
            }
        }
    }

    public function testAcceptsValidReminderSettingsAndInheritedValues(): void
    {
        $this->expectNotToPerformAssertions();
        $validator = $this->validator();
        $validator->validate([
            'reminders' => ['value' => '1'],
            'reminder_days' => ['value' => '1'],
            'reminder_time' => ['value' => '00:00'],
        ], 'shop');
        $validator->validate([
            'reminders' => ['value' => '0'],
            'reminder_days' => ['value' => 7],
            'reminder_time' => ['value' => '23:59'],
        ], null);
        $validator->validate([
            'reminders' => ['inherit' => '1', 'value' => 'yes'],
            'reminder_days' => ['inherit' => '1', 'value' => '8'],
            'reminder_time' => ['inherit' => '1', 'value' => '25:00'],
        ], 'shop');
    }

    #[DataProvider('invalidReminderSettings')]
    public function testRejectsMalformedReminderSettings(string $field, mixed $value, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $this->validator()->validate([$field => ['value' => $value]], 'shop');
    }

    public static function invalidReminderSettings(): array
    {
        return [
            'non-scalar' => ['reminders', ['1'], 'Enter one value per delivery setting.'],
            'invalid toggle' => ['reminders', 'yes', 'Choose Yes or No'],
            'boolean toggle' => ['reminders', true, 'Choose Yes or No'],
            'padded toggle' => ['reminders', ' 1', 'Choose Yes or No'],
            'zero days' => ['reminder_days', '0', 'Enter 1 to 7 calendar days'],
            'too many days' => ['reminder_days', '8', 'Enter 1 to 7 calendar days'],
            'non-integer days' => ['reminder_days', '1.5', 'Enter 1 to 7 calendar days'],
            'missing time' => ['reminder_time', '', 'Enter a reminder send time'],
            'non-padded time' => ['reminder_time', '9:00', 'Enter a reminder send time'],
            'invalid hour' => ['reminder_time', '24:00', 'Enter a reminder send time'],
            'invalid minute' => ['reminder_time', '09:60', 'Enter a reminder send time'],
            'trailing newline' => ['reminder_time', "09:00\n", 'Enter a reminder send time'],
        ];
    }

    private function validator(): Operations
    {
        return new Operations($this->createStub(StoreManagerInterface::class), $this->createStub(ScopeConfigInterface::class));
    }
}

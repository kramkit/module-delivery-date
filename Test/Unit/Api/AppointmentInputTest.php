<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Api;

use KramKit\DeliveryDate\Api\CustomerAppointmentInterface;
use KramKit\DeliveryDate\Model\Api\AppointmentInput;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Webapi\Rest\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppointmentInputTest extends TestCase
{
    private const BODY = ['revision' => 1, 'date' => '2028-01-12', 'reason' => 'Réunion'];

    #[DataProvider('bodies')]
    public function testRawBodyMustMatchValidatedParameters(array $body, bool $valid): void
    {
        $request = $this->createStub(Request::class);
        $request->method('getBodyParams')->willReturn($body);
        if (!$valid) {
            $this->expectException(InputException::class);
        }
        (new AppointmentInput($request))->beforeReschedule(
            $this->createStub(CustomerAppointmentInterface::class), '47', 1, '2028-01-12', 'Réunion'
        );
        self::assertTrue($valid);
    }

    public static function bodies(): iterable
    {
        yield [self::BODY, true];
        yield [['slot' => ''] + self::BODY, true];
        foreach ([1.25, true, '1', -1, null, 2] as $revision) {
            yield [['revision' => $revision] + self::BODY, false];
        }
        yield [['slot' => null] + self::BODY, false];
        yield [['date' => '2028-01-15'] + self::BODY, false];
        yield [['reason' => false] + self::BODY, false];
    }
}

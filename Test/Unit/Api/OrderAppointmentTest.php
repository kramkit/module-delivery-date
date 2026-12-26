<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Api;

use KramKit\DeliveryDate\Model\Api\OrderAppointment;
use KramKit\DeliveryDate\Model\AppointmentRevisionConflict;
use KramKit\DeliveryDate\Model\Reschedule;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class OrderAppointmentTest extends TestCase
{
    #[DataProvider('unavailableOrders')]
    public function testOutOfScopeOrdersShareOneDenial(array $data): void
    {
        $reschedule = $this->createMock(Reschedule::class);
        $reschedule->expects(self::never())->method('allowed');
        $reschedule->expects(self::never())->method('options');
        $reschedule->expects(self::never())->method('move');

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage('The delivery appointment is unavailable in this store.');
        $this->service($reschedule, $data)->reschedule('44', 9, 2, 3, '2030-10-12', '', 'New schedule');
    }

    public static function unavailableOrders(): array
    {
        return [
            'missing order' => [['entity_id' => null]],
            'another customer' => [['customer_id' => 10]],
            'another store' => [['store_id' => 3]],
            'guest order' => [['customer_is_guest' => 1]],
            'no appointment' => [['kramkit_delivery_date' => null]],
        ];
    }

    public function testGuestContextDoesNotLoadAnOrder(): void
    {
        $orders = $this->createMock(OrderFactory::class);
        $orders->expects(self::never())->method('create');
        $service = new OrderAppointment(
            $orders,
            $this->createStub(OrderResource::class),
            $this->createStub(Reschedule::class)
        );

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage('The delivery appointment is unavailable in this store.');
        $service->get('44', 0, 2);
    }

    public function testOptionsExcludeTheCurrentBookingAndExposeOnlyAvailableSlots(): void
    {
        $reschedule = $this->createMock(Reschedule::class);
        $reschedule->expects(self::once())->method('options')->with(self::isInstanceOf(Order::class), 'customer', 9)
            ->willReturn([
                ['date' => '2030-10-10', 'slots' => [], 'reason' => 'blackout'],
                ['date' => '2030-10-11', 'slots' => [['id' => '', 'limit' => 0]], 'reason' => ''],
                ['date' => '2030-10-12', 'slots' => [['id' => '09:00-10:00', 'limit' => 5]], 'reason' => ''],
            ]);

        $options = $this->service($reschedule, [])->options('44', 9, 2);

        self::assertSame([
            'revision' => 3,
            'timezone' => 'Europe/Paris',
            'days' => [['date' => '2030-10-12', 'slots' => [['id' => '09:00-10:00']]]],
        ], $options->toArray());
        self::assertSame('09:00-10:00', $options->getDays()[0]->getSlots()[0]->getId());
    }

    public function testClosedAppointmentCanBeReadAndCannotBeMoved(): void
    {
        $reschedule = $this->createMock(Reschedule::class);
        $reschedule->method('allowed')->willReturn(false);
        $reschedule->method('options')->willReturn([]);
        $reschedule->expects(self::never())->method('move');
        $service = $this->service($reschedule, [], [], []);

        $appointment = $service->get('44', 9, 2);
        self::assertSame('2030-10-11', $appointment->getDate());
        self::assertFalse($appointment->getCanReschedule());
        self::assertSame([], $service->options('44', 9, 2)->getDays());

        $this->expectException(InputException::class);
        $this->expectExceptionMessage('This delivery cannot be changed.');
        $service->reschedule('44', 9, 2, 3, '2030-10-12', '', 'New schedule');
    }

    public function testStaleRevisionIsRejectedBeforeTheMove(): void
    {
        $reschedule = $this->createMock(Reschedule::class);
        $reschedule->method('allowed')->willReturn(true);
        $reschedule->expects(self::never())->method('move');

        $this->expectException(AppointmentRevisionConflict::class);
        $this->service($reschedule, [])->reschedule('44', 9, 2, 2, '2030-10-12', '', 'New schedule');
    }

    public function testRevisionConflictUnderTheLockIsPreserved(): void
    {
        $reschedule = $this->createMock(Reschedule::class);
        $reschedule->method('allowed')->willReturn(true);
        $reschedule->expects(self::once())->method('move')
            ->with(44, 3, 'customer', 9, '2030-10-12', '', 'Nouvel horaire', 2)
            ->willThrowException(new AppointmentRevisionConflict(__('The order changed.')));

        $this->expectException(AppointmentRevisionConflict::class);
        $this->service($reschedule, [])->reschedule('44', 9, 2, 3, '2030-10-12', '', 'Nouvel horaire');
    }

    public function testSuccessfulMoveUsesTheScopedActorAndReadsTheNewSnapshot(): void
    {
        $reschedule = $this->createMock(Reschedule::class);
        $reschedule->method('allowed')->willReturn(true);
        $reschedule->expects(self::once())->method('move')->with(44, 3, 'customer', 9, '2030-10-12', '', 'New schedule', 2);

        $service = $this->service($reschedule, [], [
            'kramkit_delivery_date' => '2030-10-12',
            'kramkit_delivery_revision' => 4,
        ]);

        self::assertSame([
            'date' => '2030-10-12',
            'slot' => '',
            'timezone' => 'Europe/Paris',
            'revision' => 4,
            'can_reschedule' => true,
        ], $service->reschedule('44', 9, 2, 3, '2030-10-12', '', 'New schedule')->toArray());
    }

    private function service(Reschedule $reschedule, array ...$snapshots): OrderAppointment
    {
        $orders = $this->createStub(OrderFactory::class);
        $orders->method('create')->willReturnCallback(static function (): Order {
            $order = (new ReflectionClass(Order::class))->newInstanceWithoutConstructor();
            $order->setIdFieldName('entity_id');
            return $order;
        });
        $resource = $this->createMock(OrderResource::class);
        $resource->expects(self::exactly(count($snapshots)))->method('load')->with(self::isInstanceOf(Order::class), 44)
            ->willReturnCallback(static function (Order $order) use (&$snapshots, $resource): OrderResource {
                $order->setData(array_shift($snapshots) + [
                    'entity_id' => 44,
                    'store_id' => 2,
                    'customer_id' => 9,
                    'customer_is_guest' => 0,
                    'kramkit_delivery_date' => '2030-10-11',
                    'kramkit_delivery_slot' => null,
                    'kramkit_delivery_timezone' => 'Europe/Paris',
                    'kramkit_delivery_revision' => 3,
                ]);
                return $resource;
            });

        return new OrderAppointment($orders, $resource, $reschedule);
    }
}

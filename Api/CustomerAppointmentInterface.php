<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Api;

use KramKit\DeliveryDate\Api\Data\AppointmentInterface;
use KramKit\DeliveryDate\Api\Data\AppointmentOptionsInterface;

/** @api */
interface CustomerAppointmentInterface
{
    /**
     * Get an appointment for the signed-in customer's order in the current store.
     *
     * @param string $orderId
     * @return \KramKit\DeliveryDate\Api\Data\AppointmentInterface
     */
    public function get(string $orderId): AppointmentInterface;

    /**
     * Get alternative delivery dates and windows for this appointment.
     *
     * @param string $orderId
     * @return \KramKit\DeliveryDate\Api\Data\AppointmentOptionsInterface
     */
    public function options(string $orderId): AppointmentOptionsInterface;

    /**
     * Change the appointment if the order still has the specified delivery revision.
     *
     * @param string $orderId
     * @param int $revision
     * @param string $date
     * @param string $reason
     * @param string $slot
     * @return \KramKit\DeliveryDate\Api\Data\AppointmentInterface
     */
    public function reschedule(
        string $orderId,
        int $revision,
        string $date,
        string $reason,
        string $slot = ''
    ): AppointmentInterface;
}

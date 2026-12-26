<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Api;

use KramKit\DeliveryDate\Api\CustomerAppointmentInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Webapi\Rest\Request;

/** Reject lossy REST scalar conversions and query overrides before they can change an appointment. */
class AppointmentInput
{
    public function __construct(private readonly Request $request)
    {
    }

    public function beforeReschedule(
        CustomerAppointmentInterface $subject,
        string $orderId,
        int $revision,
        string $date,
        string $reason,
        string $slot = ''
    ): void {
        $body = $this->request->getBodyParams();
        if ($revision < 0 || ($body['revision'] ?? null) !== $revision
            || ($body['date'] ?? null) !== $date || ($body['reason'] ?? null) !== $reason
            || (array_key_exists('slot', $body) ? $body['slot'] : '') !== $slot
        ) {
            throw new InputException(__('Send the original integer revision and delivery details in the request body.'));
        }
    }
}

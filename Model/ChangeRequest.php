<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use KramKit\DeliveryDate\Model\Adapter\Choice;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;

class ChangeRequest
{
    public function __construct(private readonly Validator $formKey, private readonly Reschedule $reschedule)
    {
    }

    public function execute(RequestInterface $request, string $actor, int $actorId): void
    {
        $choice = $request->getParam('appointment');
        $revision = $request->getParam('revision');
        $order = $request->getParam('order_id');
        $reason = $request->getParam('reason');
        if (!$this->formKey->validate($request) || !is_string($choice) || !is_string($reason)
            || !is_scalar($order) || !ctype_digit((string)$order)
            || !is_scalar($revision) || !ctype_digit((string)$revision)
        ) {
            throw new LocalizedException(__('Reload the order and check the delivery details.'));
        }
        [$date, $slot] = Choice::split($choice);
        $this->reschedule->move((int)$order, (int)$revision, $actor, $actorId, $date, $slot, $reason);
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Resolver;

use KramKit\DeliveryDate\Model\Api\OrderAppointment;
use KramKit\DeliveryDate\Model\AppointmentRevisionConflict;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Query\Uid;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;

class Appointment implements ResolverInterface
{
    public function __construct(private readonly OrderAppointment $appointments, private readonly Uid $uid)
    {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        if (!$context instanceof ContextInterface || $context->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER
            || !$context->getExtensionAttributes()->getIsCustomer()
        ) {
            throw new GraphQlNoSuchEntityException(__('The delivery appointment is unavailable in this store.'));
        }

        $input = $args['input'] ?? $args;
        $orderId = $this->orderId((string)($input['order_id'] ?? ''));
        $customerId = (int)$context->getUserId();
        $storeId = (int)$context->getExtensionAttributes()->getStore()?->getId();

        try {
            return match ($field->getName()) {
                'kramkitDeliveryAppointment' => $this->appointments->get($orderId, $customerId, $storeId)->toArray(),
                'kramkitDeliveryAppointmentOptions' => $this->appointments->options($orderId, $customerId, $storeId)->toArray(),
                'rescheduleKramKitDeliveryAppointment' => $this->appointments->reschedule(
                    $orderId,
                    $customerId,
                    $storeId,
                    $input['revision'],
                    $input['date'],
                    $input['slot'] ?? '',
                    $input['reason']
                )->toArray(),
            };
        } catch (NoSuchEntityException $e) {
            throw new GraphQlNoSuchEntityException(__('The delivery appointment is unavailable in this store.'), $e);
        } catch (AppointmentRevisionConflict | InputException $e) {
            throw new GraphQlInputException(__($e->getRawMessage(), $e->getParameters()), $e);
        }
    }

    private function orderId(string $uid): string
    {
        if (strlen($uid) > 16 || !$this->uid->isValidBase64($uid)) {
            return '';
        }
        return (string)$this->uid->decode($uid);
    }
}

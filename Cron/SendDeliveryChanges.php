<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Cron;

use KramKit\DeliveryDate\Model\Notification\Mail;
use KramKit\DeliveryDate\Model\Notification\Outbox;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class SendDeliveryChanges
{
    private const LOCK = 'kramkit_delivery_date_notifications';

    public function __construct(
        private readonly Outbox $outbox,
        private readonly Mail $mail,
        private readonly StoreManagerInterface $stores,
        private readonly LockManagerInterface $lock,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        if (!$this->lock->lock(self::LOCK, 0)) {
            return;
        }

        try {
            $this->outbox->expireClaims();
            foreach ($this->outbox->due() as $change) {
                $this->process($change);
            }
        } finally {
            $this->lock->unlock(self::LOCK);
        }
    }

    private function process(array $change): void
    {
        $changeId = (int)$change['change_id'];
        $previousAttempts = (int)$change['attempts'];
        if (!$this->outbox->claim($changeId, $previousAttempts)) {
            return;
        }
        $attempt = $previousAttempts + 1;
        $orderId = (int)$change['order_id'];
        $sending = false;

        try {
            $order = $this->outbox->order($orderId);
            if (!$this->isCurrent($order, $change)) {
                $this->outbox->finish($changeId, $attempt, 'skipped');
                return;
            }
            $transport = $this->mail->prepare($order);
            $storeId = (int)$order['store_id'];
            $result = $this->outbox->withOrderLock($orderId, function (?array $current) use (
                $change, $changeId, $attempt, $order, $storeId, $transport, &$sending
            ): string {
                if (!$this->outbox->hasClaim($changeId, $attempt)) {
                    return 'uncertain';
                }
                if (!$this->isCurrent($current, $change) || (int)$current['store_id'] !== $storeId
                    || $current['customer_email'] !== $order['customer_email']
                    || $current['increment_id'] !== $order['increment_id']
                ) {
                    return 'skipped';
                }

                // Magento's transport resolves the email-disabled setting from the current store.
                $previousStore = $this->stores->getStore()->getId();
                try {
                    $this->stores->setCurrentStore($storeId);
                    $sending = true;
                    $transport->sendMessage();
                } finally {
                    $this->stores->setCurrentStore($previousStore);
                }
                return 'sent';
            });
            $this->outbox->finish($changeId, $attempt, $result);
        } catch (\Throwable) {
            if ($sending) {
                $this->logger->warning('Delivery change email handoff could not be confirmed.', ['change_id' => $changeId]);
                $this->outbox->finish($changeId, $attempt, 'uncertain');
                return;
            }
            $this->logger->warning('Delivery change email could not be prepared.', ['change_id' => $changeId]);
            $this->outbox->retry($changeId, $attempt);
        }
    }

    private function isCurrent(?array $order, array $change): bool
    {
        return $order !== null
            && $order['state'] !== Order::STATE_CANCELED
            && (int)$order['store_id'] > 0
            && (int)$order['kramkit_delivery_revision'] === (int)$change['revision']
            && $order['kramkit_delivery_date'] === $change['new_date']
            && (string)$order['kramkit_delivery_slot'] === (string)$change['new_slot']
            && $order['kramkit_delivery_timezone'] === $change['timezone']
            && (string)$order['customer_email'] !== ''
            && $this->mail->enabled((int)$order['store_id']);
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Cron;

use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Notification\Mail;
use KramKit\DeliveryDate\Model\Notification\Outbox;
use KramKit\DeliveryDate\Model\Reminder\Code;
use KramKit\DeliveryDate\Model\Reminder\Policy;
use KramKit\DeliveryDate\Model\Reminder\Queue;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class SendReminders
{
    private const LOCK = 'kramkit_delivery_date_reminders';

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Policy $policy,
        private readonly Queue $queue,
        private readonly Outbox $orders,
        private readonly Mail $mail,
        private readonly LockManagerInterface $lock,
        private readonly DateTime $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        if (!$this->lock->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $this->queue->clean();
            foreach ($this->queue->retries() as $candidate) {
                $this->attempt($candidate);
            }
            foreach ($this->stores->getStores() as $view) {
                $store = (int)$view->getId();
                try {
                    $date = $this->policy->dueDate($store, (int)$this->clock->gmtTimestamp());
                    if (!$date || !$view->isActive() || !$this->mail->transportEnabled($store)) {
                        continue;
                    }
                    $rows = $this->queue->fresh(
                        $store, $date, $this->config->timezone($store)->getName(), $this->config->methods($store),
                        $this->policy->windows($store, $date)
                    );
                    foreach ($rows as $row) {
                        $this->attempt($row);
                    }
                } catch (\Throwable) {
                    $this->logger->warning('Delivery reminders could not be checked.', ['store_id' => $store]);
                }
            }
        } finally {
            $this->lock->unlock(self::LOCK);
        }
    }

    private function attempt(array $candidate): void
    {
        $claim = null;
        $handoff = false;
        try {
            $claim = $this->queue->claim($candidate);
            if (!$claim) {
                return;
            }
            $id = (int)$claim['order_id'];
            $store = (int)$claim['store_id'];
            $order = $this->orders->order($id);
            if (!$this->current($claim, $order)) {
                $this->queue->finish($claim, 'skipped');
                return;
            }

            $code = Code::issue();
            $url = $this->stores->getStore($store)->getUrl('kramkitdelivery/reminder/index', [
                '_nosid' => true, '_secure' => true, '_scope_to_url' => true,
            ]);
            $transport = $this->mail->reminder($order, $url, $code);
            $this->orders->withOrderLock($id, function (?array $latest) use (
                $claim, $store, $order, $transport, $code, &$handoff
            ): void {
                if (!$this->queue->owns($claim)) {
                    return;
                }
                if (!$this->current($claim, $latest) || $latest['customer_email'] !== $order['customer_email']
                    || $latest['increment_id'] !== $order['increment_id']
                ) {
                    $this->queue->finish($claim, 'skipped');
                    return;
                }

                $previous = $this->stores->getStore()->getId();
                try {
                    $this->stores->setCurrentStore($store);
                    $handoff = true;
                    $transport->sendMessage();
                    $this->queue->sent(
                        $claim, Code::normalize($code), $latest['customer_email'], $this->policy->start($claim)
                    );
                } finally {
                    $this->stores->setCurrentStore($previous);
                }
            });
        } catch (\Throwable) {
            // Mailer exceptions may contain a recipient, a rendered template or the reply code.
            if (!$claim) {
                $this->logger->warning('A delivery reminder could not be claimed.');
                return;
            }
            $context = ['reminder_id' => (int)$claim['reminder_id']];
            if ($handoff) {
                $this->logger->warning('The reminder handoff could not be confirmed.', $context);
                $this->queue->finish($claim, 'uncertain');
            } else {
                $this->logger->warning('The delivery reminder could not be prepared.', $context);
                $this->queue->retry($claim);
            }
        }
    }

    private function current(array $claim, ?array $order): bool
    {
        $store = (int)$claim['store_id'];
        $now = (int)$this->clock->gmtTimestamp();
        return $this->policy->eligible($claim, $order, $now)
            && $this->policy->dueDate($store, $now) === $claim['delivery_date']
            && in_array((string)$claim['delivery_slot'], $this->policy->windows($store, $claim['delivery_date']), true)
            && $this->stores->getStore($store)->isActive()
            && $this->mail->transportEnabled($store)
            && !$this->queue->shipped((int)$claim['order_id']);
    }
}

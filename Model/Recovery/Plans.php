<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Recovery;

use Magento\Backend\Model\Session;
use Magento\Framework\Exception\LocalizedException;

/** Store only the exact approved destinations and concurrency guards in the Admin session. */
class Plans
{
    private const KEY = 'kramkit_delivery_plans';
    private const TTL = 600;
    private const MAX_PENDING = 5;

    public function __construct(private readonly Session $session)
    {
    }

    public function remember(array $plan, int $adminId): string
    {
        $moves = [];
        foreach ($plan['rows'] as $row) {
            if ($row['issue'] !== '' || !$row['date']) {
                return '';
            }
            $moves[$row['id']] = array_intersect_key($row, array_flip([
                'store_id', 'slot', 'revision', 'date', 'new_slot', 'notify',
            ]));
        }
        if (!$moves || $adminId < 1 || count($moves) !== count($plan['rows']) || count($moves) > Request::MAX_ORDERS) {
            return '';
        }
        $token = bin2hex(random_bytes(32));
        $pending = $this->pending($adminId);
        $pending[$token] = [
            'admin' => $adminId, 'expires' => time() + self::TTL, 'store' => $plan['store'],
            'owner' => $plan['owner'], 'date' => $plan['date'], 'timezone' => $plan['timezone'], 'moves' => $moves,
        ];
        $this->session->setData(self::KEY, array_slice($pending, -self::MAX_PENDING, null, true));
        return $token;
    }

    public function consume(mixed $token, int $adminId): array
    {
        $pending = $this->pending($adminId);
        if (!is_string($token) || !isset($pending[$token])) {
            throw new LocalizedException(__('This plan has expired or was already used. Preview the changes again.'));
        }
        $plan = $pending[$token];
        unset($pending[$token]);
        $this->session->setData(self::KEY, $pending);
        return $plan;
    }

    private function pending(int $adminId): array
    {
        $now = time();
        return array_filter(
            (array)$this->session->getData(self::KEY),
            static fn (array $plan): bool => $plan['admin'] === $adminId && $plan['expires'] > $now
        );
    }
}

<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

class Dispatch
{
    private const PAGE_SIZE = 50;

    private const CURRENT_REMINDER = 'reminder.order_id = booked.entity_id'
        . ' AND reminder.revision = booked.kramkit_delivery_revision'
        . ' AND reminder.store_id = booked.store_id'
        . ' AND reminder.delivery_date = booked.kramkit_delivery_date'
        . " AND COALESCE(reminder.delivery_slot, '') = COALESCE(booked.kramkit_delivery_slot, '')"
        . ' AND reminder.timezone = booked.kramkit_delivery_timezone';

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly Fleet $fleet,
        private readonly Capacity $capacity,
        private readonly Utilization $utilization
    ) {
    }

    public function day(int $storeId, string $date, bool $includeWeek = true, ?int $page = null): array
    {
        $stores = [];
        foreach ($this->stores->getStores() as $store) {
            $stores[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
        }
        if (!$storeId) {
            $storeId = (int)$this->stores->getDefaultStoreView()->getId();
        }
        if (!isset($stores[$storeId])) {
            throw new LocalizedException(__('Select an existing store view.'));
        }
        $timezone = $this->config->timezone($storeId);
        $utc = new DateTimeZone('UTC');
        $today = new DateTimeImmutable((new DateTimeImmutable('now', $timezone))->format('Y-m-d'), $utc);
        $date = $date ?: $today->format('Y-m-d');
        $civil = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc);
        if (!$civil || $civil->format('Y-m-d') !== $date) {
            throw new LocalizedException(__('Enter a valid delivery date.'));
        }

        $db = $this->resource->getConnection('sales');
        $booked = ['booked' => $this->resource->getTableName('sales_order', 'sales')];
        $members = $this->fleet->members($storeId);
        $query = $db->select()->from($booked, [
            'entity_id', 'increment_id', 'store_id', 'state', 'status', 'shipping_description',
            Workload::MASS, Workload::MINUTES,
            'kramkit_delivery_slot', 'kramkit_delivery_timezone', 'kramkit_delivery_date', 'kramkit_delivery_revision',
        ])->where('booked.store_id IN (?)', $members)
            ->where('booked.kramkit_delivery_date = ?', $date)
            ->where('booked.state IS NULL OR booked.state <> ?', Order::STATE_CANCELED)
            ->order(['booked.kramkit_delivery_slot', 'booked.entity_id']);
        if (!$includeWeek) {
            return ['date' => $date, 'orders' => $db->fetchAll($query)];
        }
        $reminder = ['reminder' => $this->resource->getTableName('kramkit_delivery_reminder', 'sales')];
        $query->joinLeft($reminder, self::CURRENT_REMINDER, [
            'reminder_id', 'reminder_notice' => 'notice', 'reminder_reply' => 'reply',
        ]);
        $schedule = $this->config->schedule($this->fleet->owner($storeId));
        $load = $this->config->workload($storeId);
        $week = [];
        $monday = $civil->modify('monday this week');
        $sunday = $monday->modify('+6 days');
        $reviewEnd = $today->modify('+89 days');
        $reviewFrom = $today->format('Y-m-d');
        $reviewThrough = $reviewEnd->format('Y-m-d');
        $help = $db->select()->from($reminder, ['delivery_date', 'requests' => new \Zend_Db_Expr('COUNT(*)')])
            ->joinInner($booked, self::CURRENT_REMINDER, [])
            ->where('reminder.reply = ?', 'help')
            ->where('reminder.store_id IN (?)', $members)
            ->where('reminder.delivery_date >= ?', $reviewFrom)
            ->where('reminder.delivery_date <= ?', $reviewThrough)
            ->where('booked.state IS NULL OR booked.state <> ?', Order::STATE_CANCELED)
            ->group('reminder.delivery_date')
            ->order('reminder.delivery_date');
        if ($monday <= $reviewEnd->modify('+1 day') && $sunday >= $today->modify('-1 day')) {
            $ranges = [[min($monday, $today)->format('Y-m-d'), max($sunday, $reviewEnd)->format('Y-m-d')]];
            $totals = $this->capacity->counts(
                $storeId, min($monday, $today)->format('Y-m-d'), max($sunday, $reviewEnd)->format('Y-m-d'),
                null, $load !== null
            );
        } else {
            $ranges = [[$reviewFrom, $reviewThrough], [$monday->format('Y-m-d'), $sunday->format('Y-m-d')]];
            // Keep both reads bounded when the selected date is far from the upcoming review period.
            $totals = $this->capacity->counts($storeId, $reviewFrom, $reviewThrough, null, $load !== null)
                + $this->capacity->counts(
                    $storeId, $monday->format('Y-m-d'), $sunday->format('Y-m-d'), null, $load !== null
                );
        }
        $pagination = null;
        if ($page !== null) {
            $total = (int)($totals[$date]['total'] ?? 0);
            $pages = max(1, (int)ceil($total / self::PAGE_SIZE));
            $page = max(1, min($page, $pages));
            $offset = ($page - 1) * self::PAGE_SIZE;
            $pagination = [
                'page' => $page, 'pages' => $pages, 'pageSize' => self::PAGE_SIZE, 'total' => $total,
                'from' => $total ? $offset + 1 : 0, 'through' => min($offset + self::PAGE_SIZE, $total),
            ];
            // Aggregate all current reminder statuses before limiting the displayed orders.
            $reminders = clone $query;
            $reminders->reset(\Magento\Framework\DB\Select::COLUMNS)
                ->reset(\Magento\Framework\DB\Select::ORDER)
                ->columns([
                    'reminder_status' => new \Zend_Db_Expr(
                        "CASE WHEN reminder.reminder_id IS NULL THEN 'none'"
                        . " WHEN reminder.reply IN ('help', 'confirmed', 'resolved') THEN reminder.reply"
                        . " WHEN reminder.notice = 'sent' THEN 'unanswered'"
                        . " WHEN reminder.notice IN ('sending', 'pending', 'failed', 'uncertain', 'skipped')"
                        . " THEN reminder.notice ELSE 'unknown' END"
                    ),
                    'used' => new \Zend_Db_Expr('COUNT(*)'),
                ])->group('reminder_status');
            $reminderCounts = $total ? array_map('intval', $db->fetchPairs($reminders)) : [];
            $query->limit(self::PAGE_SIZE, $offset);
            $counts = $totals[$date] ?? ['total' => 0, 'slots' => []];
        } else {
            $counts = ['total' => 0, 'slots' => [], 'load' => [], 'window_load' => []];
            $reminderCounts = [];
        }
        $orders = $pagination !== null && $pagination['total'] === 0 ? [] : $db->fetchAll($query);
        if ($page === null) {
            $counts['total'] = count($orders);
        }
        foreach ($orders as &$order) {
            $id = (string)$order['kramkit_delivery_slot'];
            $status = $this->reminderStatus($order);
            $order['reminder_status'] = $status;
            if ($page === null) {
                $counts['slots'][$id] = ($counts['slots'][$id] ?? 0) + 1;
                $reminderCounts[$status] = ($reminderCounts[$status] ?? 0) + 1;
            }
            if (!$load) {
                continue;
            }
            $missing = $order[Workload::MASS] === null || $order[Workload::MINUTES] === null;
            $mass = (int)$order[Workload::MASS];
            $time = (int)$order[Workload::MINUTES];
            if ($page === null) {
                $counts['window_load'][$id] ??= [];
                Workload::add($counts['load'], $mass, $time, (int)$missing);
                Workload::add($counts['window_load'][$id], $mass, $time, (int)$missing);
            }
            $order['work'] = $missing ? __('Measure booking') : __('%1 %2 · %3 min',
                $load->policy->formatMass($mass), $load->policy->weightUnit() === 'lbs' ? __('lb') : __('kg'), $time);
        }
        unset($order);
        // Unbounded callers retain totals from their complete order list; pages use the day aggregate.
        $totals[$date] = $counts;
        $review = [];
        for ($i = 0; $i < 7; $i++) {
            $key = $monday->modify("+$i days")->format('Y-m-d');
            $week[$key] = $this->utilization->summarize($schedule, $key, $load, $totals[$key] ?? [], $timezone);
        }
        ksort($totals);
        foreach ($totals as $key => $total) {
            if ($key < $reviewFrom || $key > $reviewThrough || $total['total'] === 0) {
                continue;
            }
            $summary = $week[$key] ?? $this->utilization->summarize($schedule, $key, $load, $total, $timezone);
            $issues = $this->utilization->conflicts($summary);
            if ($issues !== []) {
                $review[$key] = $issues;
            }
        }
        $occupied = $totals;
        if ($this->config->holdMinutes($storeId) > 0) {
            foreach ($ranges as [$from, $through]) {
                $occupied = $this->capacity->withHolds($occupied, $storeId, $from, $through, $load !== null);
            }
        }
        foreach ($week as $key => &$summary) {
            $combined = ($occupied[$key]['total'] ?? 0) === $summary['used']
                ? $summary
                : $this->utilization->summarize($schedule, $key, $load, $occupied[$key] ?? [], $timezone);
            $summary['occupied_missing'] = $combined['missing'];
            $summary['holds'] = max(0, $combined['used'] - $summary['used']);
            $summary['occupied_metrics'] = $combined['metrics'];
            foreach ($combined['windows'] as $id => $window) {
                if (!isset($summary['windows'][$id])) {
                    $empty = $this->utilization->summarize(
                        $schedule, $key, $load, ['slots' => [$id => 0]], $timezone
                    );
                    $summary['windows'][$id] = $empty['windows'][$id];
                    $summary['windows'][$id]['warning'] = false;
                }
                $summary['windows'][$id]['holds'] = max(0, $window['used'] - $summary['windows'][$id]['used']);
                $summary['windows'][$id]['occupied_missing'] = $window['missing'];
                $summary['windows'][$id]['occupied_metrics'] = $window['metrics'];
            }
        }
        unset($summary);
        $first = $civil >= $today && $civil < $reviewEnd ? $civil->modify('+1 day') : null;
        return $week[$date] + [
            'planFrom' => $first?->format('Y-m-d') ?? '',
            'planThrough' => $first ? min($first->modify('+6 days'), $reviewEnd)->format('Y-m-d') : '',
            'views' => $stores, 'store' => $storeId, 'timezone' => $timezone->getName(),
            'previous' => $civil->modify('-1 day')->format('Y-m-d'), 'next' => $civil->modify('+1 day')->format('Y-m-d'),
            'orders' => $orders, 'week' => $week, 'hasLoad' => $load !== null,
            'upcomingConflicts' => $review, 'reviewFrom' => $reviewFrom, 'reviewThrough' => $reviewThrough,
            'reminderCounts' => $reminderCounts,
            'upcomingHelp' => array_map('intval', $db->fetchPairs($help)),
        ] + ($pagination === null ? [] : ['pagination' => $pagination]);
    }

    private function reminderStatus(array $order): string
    {
        if ($order['reminder_id'] === null) {
            return 'none';
        }
        if (in_array($order['reminder_reply'], ['help', 'confirmed', 'resolved'], true)) {
            return $order['reminder_reply'];
        }
        return match ($order['reminder_notice']) {
            'sent' => 'unanswered',
            'sending', 'pending', 'failed', 'uncertain', 'skipped' => $order['reminder_notice'],
            default => 'unknown',
        };
    }
}

<?php

declare(strict_types=1);

use KramKit\DeliveryDate\Model\Calendar\Export;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Workload;
use KramKit\DeliveryDate\Model\Dispatch;
use KramKit\DeliveryDate\Model\PackingSheet;
use KramKit\DeliveryDate\Model\Reschedule;
use KramKit\DeliveryDate\Model\OrderDetails;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

if (PHP_SAPI !== 'cli' || !is_file('app/bootstrap.php') || !ctype_digit($argv[1] ?? '')
    || !isset($argv[2], $argv[3], $argv[4])
) {
    fwrite(STDERR, "Run from the Magento root with ORDER_ID YYYY-MM-DD WINDOW_OR_DASH TIMEZONE.\n");
    exit(1);
}
require 'app/bootstrap.php';
$services = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$orderId = (int)$argv[1];
$date = $argv[2];
$slot = $argv[3] === '-' ? '' : $argv[3];
$zone = $argv[4];
$verify = static function (bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
};
$order = $services->get(OrderRepositoryInterface::class)->get($orderId);
$verify($order->getData('kramkit_delivery_date') === $date, 'Local order date mismatch.');
$verify((string)$order->getData('kramkit_delivery_slot') === $slot, 'Order window mismatch.');
$verify($order->getData('kramkit_delivery_timezone') === $zone, 'Store time zone mismatch.');
$rows = $services->get(OrderDetails::class)->rows($order);
$verify($rows[0]['value'] === $date, 'Order view is missing its delivery date.');

$resource = $services->get(ResourceConnection::class);
$sales = $resource->getConnection('sales');
$grid = $sales->fetchRow(
    $sales->select()->from($resource->getTableName('sales_order_grid', 'sales'), [
        'kramkit_delivery_date', 'kramkit_delivery_slot',
    ])->where('entity_id = ?', $orderId)
);
$verify($grid && $grid['kramkit_delivery_date'] === $date && (string)$grid['kramkit_delivery_slot'] === $slot,
    'Grid mismatch. Check whether the asynchronous order grid job has run.'
);

$checkout = $resource->getConnection('checkout');
$quote = $checkout->fetchRow(
    $checkout->select()->from($resource->getTableName('quote', 'checkout'), [
        'is_active', 'kramkit_delivery_selection',
    ])->where('entity_id = ?', (int)$order->getQuoteId())
);
$verify($quote && !(bool)$quote['is_active'] && !$quote['kramkit_delivery_selection'],
    'Expected an inactive quote without a delivery draft.'
);
if ($order->getState() !== Order::STATE_CANCELED) {
    $hold = $sales->fetchOne(
        $sales->select()->from($resource->getTableName('kramkit_delivery_hold', 'sales'), 'quote_id')
            ->where('quote_id = ?', (int)$order->getQuoteId())
    );
    $verify($hold === false, 'Expected the delivery hold to be removed after placement.');
}
$revision = (int)$order->getData('kramkit_delivery_revision');
$history = $services->get(Reschedule::class)->history($orderId);
$verify(count($history) === min(50, $revision), 'Delivery change history length mismatch.');
if ($revision > 0) {
    $verify((int)$history[0]['revision'] === $revision && $history[0]['new_date'] === $date
        && (string)$history[0]['new_slot'] === $slot && $history[0]['timezone'] === $zone,
        'Last change does not match the current delivery.'
    );
}
$board = $services->get(Dispatch::class)->day((int)$order->getStoreId(), $date);
$appointments = array_column($board['orders'], null, 'entity_id');
if ($order->getState() === Order::STATE_CANCELED) {
    $verify(!isset($appointments[$orderId]), 'Canceled order still appears on the delivery schedule.');
} else {
    $verify(isset($appointments[$orderId]), 'Order missing from the delivery schedule.');
    $calendar = $services->get(Export::class)->content([$appointments[$orderId]], 'example.com');
    $verify(str_contains($calendar, "UID:delivery-$orderId@example.com\r\n")
        && str_contains($calendar, "SEQUENCE:$revision\r\n"), 'Calendar UID or revision mismatch.');
    $sheet = $services->get(PackingSheet::class)->forOrder($order);
    $verify($sheet['date'] === $date && $sheet['window'] === $slot && $sheet['timezone'] === $zone
        && $sheet['number'] === (string)$order->getIncrementId(), 'Packing sheet mismatch.');
    $usage = $services->get(Capacity::class)->counts((int)$order->getStoreId(), $date, $date, null, $board['hasLoad']);
    $verify(count($board['week']) === 7 && $board['used'] === $usage[$date]['total'], 'Dispatch week or daily total mismatch.');
    if ($board['hasLoad']) {
        $load = $usage[$date]['window_load'][$slot] ?? [];
        $verify($order->getData(Workload::MASS) !== null && $order->getData(Workload::MINUTES) !== null,
            'Booking has no load measurements. Review kramkit:delivery:measure.'
        );
        $verify(!empty($appointments[$orderId]['work'])
            && ($load['mass'] ?? -1) >= (int)$order->getData(Workload::MASS)
            && ($load['minutes'] ?? -1) >= (int)$order->getData(Workload::MINUTES),
            'Dispatch or window measurements are inconsistent.'
        );
    }
    $verify(($usage[$date]['slots'][$slot] ?? 0) > 0, 'Order missing from delivery capacity.');
}
echo "Verified order, grid, quote cleanup, change history, dispatch and applicable booking details.\n";

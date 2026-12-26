<?php

declare(strict_types=1);

use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Dispatch;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file('app/bootstrap.php') || !ctype_digit($argv[1] ?? '')
    || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $argv[2] ?? '')
    || !preg_match('/^(?:-|\d{2}:\d{2}-\d{2}:\d{2})$/D', $argv[3] ?? '')
) {
    fwrite(STDERR, "Run from the Magento root with QUOTE_ID YYYY-MM-DD WINDOW_OR_DASH.\n");
    exit(1);
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$id = (int)$argv[1];
$date = $argv[2];
$slot = $argv[3] === '-' ? '' : $argv[3];
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection('checkout');
$store = (int)$db->fetchOne(
    $db->select()->from($resource->getTableName('quote', 'checkout'), 'store_id')
        ->where('entity_id = ?', $id)->where('is_active = 1')
);
if (!$store) {
    throw new RuntimeException('Expected an active test cart.');
}
$om->get(StoreManagerInterface::class)->setCurrentStore($store);
$quote = $om->get(CartRepositoryInterface::class)->getActive($id, [$store]);
$method = (string)$quote->getShippingAddress()->getShippingMethod();
$selection = $om->get(Booking::class)->options($quote, $method)['selection'];
if (!$selection || $selection['date'] !== $date || $selection['slot'] !== $slot || $selection['hold_seconds'] <= 0) {
    throw new RuntimeException('Expected a matching, available selection with a live checkout hold.');
}
$capacity = $om->get(Capacity::class);
$includeLoad = $om->get(Config::class)->workload($store) !== null;
$orders = $capacity->counts($store, $date, $date, null, $includeLoad);
$all = $capacity->withHolds($orders, $store, $date, $date, $includeLoad);
$others = $capacity->withHolds($orders, $store, $date, $date, $includeLoad, $id);
$board = $om->get(Dispatch::class)->day($store, $date);
if (($all[$date]['total'] ?? 0) !== ($others[$date]['total'] ?? 0) + 1
    || ($all[$date]['slots'][$slot] ?? 0) !== ($others[$date]['slots'][$slot] ?? 0) + 1
    || $board['used'] !== ($orders[$date]['total'] ?? 0)
    || $board['used'] + $board['holds'] !== $all[$date]['total']
    || $board['holds'] < 1 || ($board['windows'][$slot]['holds'] ?? 0) < 1
) {
    throw new RuntimeException('Inconsistent delivery hold totals. Repeat on a quiet calendar before expiry.');
}
echo "Verified the active cart selection, capacity exclusion and separate dispatch totals.\n";

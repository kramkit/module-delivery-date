<?php

declare(strict_types=1);

use KramKit\DeliveryDate\Model\Availability;
use KramKit\DeliveryDate\Model\Booking;
use KramKit\DeliveryDate\Model\Config;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file('app/bootstrap.php') || !ctype_digit($argv[1] ?? '')
    || !ctype_digit($argv[2] ?? '20') || (int)($argv[2] ?? 20) < 5 || (int)($argv[2] ?? 20) > 100
) {
    fwrite(STDERR, "Run from the Magento root with an active test QUOTE_ID and optionally 5 to 100 samples.\n");
    exit(1);
}
require 'app/bootstrap.php';
$services = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$resource = $services->get(ResourceConnection::class);
$db = $resource->getConnection('checkout');
$id = (int)$argv[1];
$samples = (int)($argv[2] ?? 20);
$store = (int)$db->fetchOne(
    $db->select()->from($resource->getTableName('quote', 'checkout'), 'store_id')
        ->where('entity_id = ?', $id)->where('is_active = 1')
);
if (!$store) {
    throw new RuntimeException('Choose an active test cart.');
}
$services->get(StoreManagerInterface::class)->setCurrentStore($store);
$quote = $services->get(CartRepositoryInterface::class)->getActive($id, [$store]);
$address = $quote->getShippingAddress();
$method = (string)$address->getShippingMethod();
$config = $services->get(Config::class);
$booking = $services->get(Booking::class);
$availability = $services->get(Availability::class);
if (!$config->eligible($store, $method) || $quote->isVirtual() || $quote->getIsMultiShipping()) {
    throw new RuntimeException('Save an eligible shipping method on a single-address physical test cart first.');
}
$schedule = $config->schedule(
    $store, $method, (string)$address->getCountryId(), (string)$address->getPostcode(),
    $config->physicalSkus($quote->getAllItems()), (int)$quote->getCustomerGroupId()
);
$load = $config->workload($store)?->forQuote($quote);
$read = static fn (): array => $booking->options($quote, $method, includeSelection: false)['days'];
$estimate = static fn (): ?string => $availability->firstDate($store, $schedule, $load, $id);
$measure = static function (callable $call) use ($samples): array {
    for ($i = 0; $i < 3; $i++) {
        $call();
    }
    $values = [];
    for ($i = 0; $i < $samples; $i++) {
        $start = hrtime(true);
        $call();
        $values[] = (hrtime(true) - $start) / 1_000_000;
    }
    sort($values, SORT_NUMERIC);
    return [
        'p50_ms' => round($values[(int)ceil($samples * 0.50) - 1], 3),
        'p95_ms' => round($values[(int)ceil($samples * 0.95) - 1], 3),
        'max_ms' => round(max($values), 3),
    ];
};
$days = $read();
$open = array_values(array_filter($days, static fn (array $day): bool => $day['slots'] !== []));
$first = $open[0] ?? null;
if (($first['date'] ?? null) !== $estimate()) {
    throw new RuntimeException('Availability changed during measurement. Repeat on a quiet, stable test calendar.');
}
$result = [
    'samples_per_operation' => $samples,
    'horizon_days' => count($days),
    'available_days' => count($open),
    'checkout_options' => $measure($read),
    'earliest_date' => $measure($estimate),
    'single_date' => $first ? $measure(static fn () => $availability->assertAvailable(
        $store, $schedule, $first['date'], $first['slots'][0]['id'], workload: $load, excludeQuoteId: $id
    )) : null,
];
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";

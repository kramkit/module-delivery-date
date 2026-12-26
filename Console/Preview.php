<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Console;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use KramKit\DeliveryDate\Model\Calendar\Calendar;
use KramKit\DeliveryDate\Model\Capacity;
use KramKit\DeliveryDate\Model\Config;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreIsInactiveException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Preview extends Command
{
    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly Config $config,
        private readonly Capacity $capacity,
        private readonly Calendar $calendar
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:delivery:preview')
            ->setDescription('Preview availability using the current delivery schedule and booking counts.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code')
            ->addOption('method', null, InputOption::VALUE_REQUIRED, 'Shipping method as carrier_method')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Two-letter destination country', '')
            ->addOption('postcode', null, InputOption::VALUE_REQUIRED, 'Destination postcode', '')
            ->addOption('group', null, InputOption::VALUE_REQUIRED, 'Magento customer group ID, zero for guests', '0')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Physical item SKU')
            ->addOption('weight', null, InputOption::VALUE_REQUIRED, 'Total shipment weight in the selected store unit')
            ->addOption('minutes', null, InputOption::VALUE_REQUIRED, 'Override total service minutes for this simulation')
            ->addOption('at', null, InputOption::VALUE_REQUIRED, 'ISO 8601 instant, e.g. 2026-12-28T08:30:00+01:00');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeCode = $input->getOption('store');
        $method = $input->getOption('method');
        if (!is_string($storeCode) || preg_match('/\A[a-z][a-z0-9_]*\z/', $storeCode) !== 1) {
            $output->writeln('<error>Enter a store view code with --store.</error>');
            return self::INVALID;
        }
        if (!is_string($method) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*_[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $method) !== 1) {
            $output->writeln('<error>Enter a shipping method as carrier_method with --method.</error>');
            return self::INVALID;
        }

        $group = $input->getOption('group');
        if (!is_string($group) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $group) || (int)$group > 4294967295) {
            $output->writeln('<error>Enter a valid customer group ID with --group.</error>');
            return self::INVALID;
        }
        $utc = new DateTimeZone('UTC');
        $at = $input->getOption('at');
        $instant = is_string($at) ? $this->parseInstant($at) : null;
        if ($at !== null && $instant === null) {
            $output->writeln('<error>Enter --at as an ISO 8601 date and time with an explicit UTC offset.</error>');
            return self::INVALID;
        }
        $instant ??= new DateTimeImmutable('now', $utc);

        try {
            $storeId = (int) $this->stores->getActiveStoreByCode($storeCode)->getId();
        } catch (NoSuchEntityException | StoreIsInactiveException) {
            $storeId = 0;
        }
        if ($storeId < 1) {
            $output->writeln('<error>Choose the code of an active storefront.</error>');
            return self::INVALID;
        }

        $timezone = $this->config->timezone($storeId);
        $now = $instant->setTimezone($timezone);
        $output->writeln(sprintf('Store %s | Shipping method %s', $storeCode, $method));
        $output->writeln(sprintf('Store clock %s (%s)', $now->format(DATE_ATOM), $timezone->getName()));

        if (!$this->config->eligible($storeId, $method)) {
            $output->writeln('Delivery date booking is unavailable for this shipping method in this store view.');
            return self::SUCCESS;
        }

        try {
            $workload = $this->config->workload($storeId);
            $schedule = $this->config->schedule(
                $storeId, $method, (string)$input->getOption('country'),
                (string)$input->getOption('postcode'), (array)$input->getOption('sku'), (int)$group
            );
        } catch (LocalizedException | InvalidArgumentException) {
            $output->writeln('<error>Review the delivery schedule settings for this store view.</error>');
            return self::FAILURE;
        }

        $output->writeln(sprintf(
            'Customer group %d | Minimum working days %d | Local cutoff %s',
            (int)$group,
            $schedule->leadDays,
            $schedule->cutoff === null ? 'none' : sprintf('%02d:%02d', intdiv($schedule->cutoff, 60), $schedule->cutoff % 60)
        ));
        $weight = $input->getOption('weight');
        $minutes = $input->getOption('minutes');
        if (!$workload && ($weight !== null || $minutes !== null)) {
            $output->writeln('<error>Configure vehicle and service limits before simulating a load.</error>');
            return self::INVALID;
        }
        if ($workload) {
            try {
                $workload = $workload->example($weight ?? '0', (array)$input->getOption('sku'), $minutes);
            } catch (InvalidArgumentException $error) {
                $output->writeln($error->getMessage(), OutputInterface::OUTPUT_PLAIN);
                return self::INVALID;
            }
            $output->writeln(sprintf(
                'The sample uses %s %s and %d minutes. %s',
                $workload->policy->formatMass($workload->demand->mass),
                $workload->policy->weightUnit() === 'lbs' ? 'lb' : 'kg',
                $workload->demand->minutes,
                $weight === null ? 'Supply --weight for a specific shipment.' : ''
            ));
        }
        $from = $now->format('Y-m-d');
        $through = (new DateTimeImmutable($from, $utc))
            ->modify('+' . ($schedule->horizon - 1) . ' days')
            ->format('Y-m-d');
        $counts = $this->capacity->counts($storeId, $from, $through, null, $workload !== null);
        $table = new Table($output);
        $table->setHeaders(['Date', 'Availability', 'Daily usage', 'Available windows']);

        $days = $this->calendar->days($schedule, $now, $counts);
        foreach ($workload ? $workload->filter($days, $counts) : $days as $day) {
            $daily = $schedule->onDate($day['date']);
            $usage = $counts[$day['date']] ?? [];
            $used = $usage['total'] ?? 0;
            $dayRemaining = $daily->dayLimit > 0 ? max(0, $daily->dayLimit - $used) : null;
            $windows = [];
            foreach ($day['slots'] as $slot) {
                $remaining = $dayRemaining;
                if ($slot['limit'] > 0) {
                    $slotRemaining = max(0, $slot['limit'] - ($usage['slots'][$slot['id']] ?? 0));
                    $remaining = $remaining === null ? $slotRemaining : min($remaining, $slotRemaining);
                }
                $windows[] = sprintf(
                    '%s (%s)',
                    $slot['id'] === '' ? 'Date only' : $slot['id'],
                    $remaining === null ? 'unlimited' : sprintf('%d remaining', $remaining)
                );
            }

            $table->addRow([
                $day['date'],
                $this->explain($day['reason'], $dayRemaining),
                sprintf('%d / %s', $used, $daily->dayLimit > 0 ? (string) $daily->dayLimit : 'unlimited'),
                $windows === [] ? '-' : implode("\n", $windows),
            ]);
        }

        $table->render();
        return self::SUCCESS;
    }

    private function parseInstant(string $value): ?DateTimeImmutable
    {
        $pattern = '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T(?:[01][0-9]|2[0-3]):[0-5][0-9]'
            . '(?::[0-5][0-9](?:\.[0-9]{1,6})?)?(?:Z|[+-](?:[01][0-9]|2[0-3]):?[0-5][0-9])\z/';
        if (preg_match($pattern, $value, $date) !== 1 || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            return null;
        }

        return new DateTimeImmutable($value);
    }

    private function explain(string $reason, ?int $dayRemaining): string
    {
        return match ($reason) {
            '' => 'Available',
            'mass' => 'Not enough vehicle weight capacity',
            'handling' => 'Not enough service time',
            'capacity_review' => 'Measure existing bookings first',
            'incompatible' => 'No common weekday or window for this combination',
            'route' => 'No service for this order on this weekday',
            'closed' => 'Closed for deliveries',
            'blackout' => 'Delivery blackout',
            'lead' => 'Before the earliest bookable date',
            'cutoff' => 'Same-day booking cutoff reached',
            'full' => $dayRemaining === 0 ? 'Daily capacity reached' : 'All remaining windows are full',
            'elapsed' => 'All delivery windows have started',
            'no_slots' => 'No delivery windows for this date',
        };
    }
}

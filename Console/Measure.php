<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Console;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\MeasureBookings;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreIsInactiveException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Measure extends Command
{
    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly Config $config,
        private readonly MeasureBookings $bookings
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:delivery:measure')
            ->setDescription('Preview missing weight and service measurements for upcoming fleet bookings.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code in the fleet')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'One local date within the next 90 days, including today')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Save missing measurements without changing appointments');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $code = $input->getOption('store');
        $date = $input->getOption('date');
        if (!is_string($code) || !preg_match('/^[a-z][a-z0-9_]*$/D', $code)) {
            $output->writeln('<error>Enter a store view code with --store.</error>');
            return self::INVALID;
        }
        try {
            $id = (int)$this->stores->getActiveStoreByCode($code)->getId();
            if (!$id) {
                throw new LocalizedException(__('Choose an active storefront.'));
            }
            $start = (new DateTimeImmutable('now', $this->config->timezone($id)))->format('Y-m-d');
            $end = (new DateTimeImmutable($start, new DateTimeZone('UTC')))->modify('+89 days')->format('Y-m-d');
            if ($date !== null && (!is_string($date) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) || $date < $start || $date > $end)
            ) {
                $output->writeln('<error>Enter a valid --date in YYYY-MM-DD format, today through 89 days ahead.</error>');
                return self::INVALID;
            }
            $apply = (bool)$input->getOption('apply');
            $output->writeln($apply ? 'Saving missing measurements.' : 'Preview only. Use --apply to save missing measurements.');
            $total = $review = 0;
            foreach ($this->bookings->run($id, $date ?? $start, $date ?? $end, $apply) as $row) {
                ++$total;
                if (in_array($row['status'], ['review', 'changed'], true)) {
                    ++$review;
                }
                $output->writeln(sprintf('%s | Order ID %d | %s | %s min | %s', $row['date'], $row['id'],
                    $row['mass'] ?? '-', $row['minutes'] ?? '-', $row['status']));
            }
            $output->writeln(sprintf('%d bookings checked, %d require a fresh review.', $total, $review));
            return $review ? self::FAILURE : self::SUCCESS;
        } catch (LocalizedException | StoreIsInactiveException $exception) {
            $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_PLAIN);
            return self::FAILURE;
        }
    }
}

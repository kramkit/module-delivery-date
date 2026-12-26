<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Console;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Notification\Mail;
use KramKit\DeliveryDate\Model\Reminder\Policy;
use KramKit\DeliveryDate\Model\Reminder\Queue;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreIsInactiveException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Reminders extends Command
{
    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly Config $config,
        private readonly Policy $policy,
        private readonly Queue $queue,
        private readonly Mail $mail
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:delivery:reminders')
            ->setDescription('Preview new delivery reminder counts for one store view without sending mail.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Preview candidates for a future local delivery date');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $code = $input->getOption('store');
        if (!is_string($code) || !preg_match('/^[a-z][a-z0-9_]*$/D', $code)) {
            $output->writeln('<error>Enter a store view code with --store.</error>');
            return self::INVALID;
        }
        try {
            $store = (int)$this->stores->getActiveStoreByCode($code)->getId();
            if (!$store) {
                return self::INVALID;
            }
            $output->writeln('Preview only. No messages sent or claimed.');
            $timezone = $this->config->timezone($store);
            $zone = $timezone->getName();
            $date = $input->getOption('date');
            if ($date !== null) {
                $local = (new DateTimeImmutable('now', $timezone))->format('Y-m-d');
                $today = new DateTimeImmutable($local, new DateTimeZone('UTC'));
                if (!is_string($date) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $parts)
                    || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
                    || $date <= $local || $date > $today->modify('+89 days')->format('Y-m-d')
                ) {
                    $output->writeln('<error>Choose a local delivery date from tomorrow through 89 days ahead.</error>');
                    return self::INVALID;
                }
                $output->writeln('Simulation. Counts ignore the send time and email switches.');
            }
            if (!$this->policy->enabled($store)) {
                $output->writeln('Delivery reminders are disabled for this store view.');
                if (!$date) {
                    return self::SUCCESS;
                }
            }
            $time = $this->config->operation($store, 'reminder_time');
            $days = $this->config->operation($store, 'reminder_days');
            $output->writeln(sprintf('Send time %s %s | Lead in calendar days %s', $time, $zone, $days),
                OutputInterface::OUTPUT_PLAIN);
            if (!$this->mail->transportEnabled($store)) {
                $output->writeln('Magento email is disabled for this store view.');
            }
            $date ??= $this->policy->dueDate($store, time());
            if (!$date) {
                $output->writeln('No active send window. Check the local send time and settings.');
                return self::SUCCESS;
            }
            $counts = $this->queue->preview(
                $store, $date, $zone, $this->config->methods($store), $this->policy->windows($store, $date)
            );
            $output->writeln(sprintf(
                'Delivery date %s | New candidates %d | Held for schedule review %d | Per-run limit %d',
                $date, $counts['ready'], $counts['held'], Queue::BATCH
            ));
            return self::SUCCESS;
        } catch (LocalizedException | StoreIsInactiveException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_PLAIN);
            return self::FAILURE;
        }
    }
}

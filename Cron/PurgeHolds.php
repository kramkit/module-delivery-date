<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Cron;

use KramKit\DeliveryDate\Model\Hold\Storage;

class PurgeHolds
{
    public function __construct(private readonly Storage $storage)
    {
    }

    public function execute(): void
    {
        $this->storage->purge();
    }
}

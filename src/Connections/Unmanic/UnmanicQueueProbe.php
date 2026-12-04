<?php

declare(strict_types=1);

namespace App\Connections\Unmanic;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Library\FileUse\EncoderQueueProbe;

/** Defers a file an Unmanic worker holds or its pending list waits on, through {@see UnmanicClient}. */
final class UnmanicQueueProbe extends EncoderQueueProbe
{
    public function __construct(
        private readonly UnmanicClient $unmanicClient,
        ConnectionRegistry $connectionRegistry,
        MonotonicClock $monotonicClock,
        LoggerInterface $logger,
        ?Config $config = null,
    ) {
        parent::__construct($connectionRegistry, $monotonicClock, $logger, $config);
    }

    #[\Override]
    protected function connectionType(): string
    {
        return UnmanicModule::descriptors()[0]->type;
    }

    #[\Override]
    protected function fetchInProgress(Connection $connection, string $baseUrl): ?array
    {
        return $this->unmanicClient->inProgressPaths($baseUrl);
    }

    #[\Override]
    protected function fetchQueued(Connection $connection, string $baseUrl): ?array
    {
        return $this->unmanicClient->queuedPaths($baseUrl);
    }
}

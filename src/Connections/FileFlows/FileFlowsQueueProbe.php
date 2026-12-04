<?php

declare(strict_types=1);

namespace App\Connections\FileFlows;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Library\FileUse\EncoderQueueProbe;

/** Defers a file a FileFlows runner holds or that waits to be processed, through {@see FileFlowsClient}. */
final class FileFlowsQueueProbe extends EncoderQueueProbe
{
    public function __construct(
        private readonly FileFlowsClient $fileFlowsClient,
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
        return FileFlowsModule::descriptors()[0]->type;
    }

    #[\Override]
    protected function fetchInProgress(Connection $connection, string $baseUrl): ?array
    {
        return $this->fileFlowsClient->inProgressPaths($baseUrl, $connection->apiKey);
    }

    #[\Override]
    protected function fetchQueued(Connection $connection, string $baseUrl): ?array
    {
        return $this->fileFlowsClient->queuedPaths($baseUrl, $connection->apiKey);
    }
}

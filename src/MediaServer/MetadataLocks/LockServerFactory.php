<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Core\Utils\ResultHandler;

/** Makes a media server of a run from its connection. */
class LockServerFactory
{
    public function __construct(private readonly ResultHandler $resultHandler) {}

    public function create(MediaServerMetadataLocks $service, Connection $connection, string $baseUrl, int $connectionId, string $id): LockServer
    {
        return new LockServer($service, $connection, $baseUrl, $connectionId, $id, (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__));
    }
}

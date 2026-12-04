<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Connections\Registry\Connection;

/** Makes a media server of a run from its connection. */
class LockServerFactory
{
    public function create(MediaServerMetadataLocks $service, Connection $connection, string $baseUrl, int $connectionId, string $id): LockServer
    {
        return new LockServer($service, $connection, $baseUrl, $connectionId, $id);
    }
}

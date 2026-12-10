<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerPause;
use App\MediaServer\SeriesWriters\SeriesWriters;

/** Makes what one run over many series shares. */
class MetadataLockRunFactory
{
    public function __construct(
        private readonly MediaServerMetadataLocksRegistry $services,
        private readonly ConnectionRegistry $connections,
        private readonly VersionedCache $cache,
        private readonly LockTargetRepository $targets,
        private readonly FieldLockRepository $records,
        private readonly LockPlanner $lockPlanner,
        private readonly UnlockPlanner $unlockPlanner,
        private readonly LockServerFactory $serverFactory,
        private readonly ResultHandler $resultHandler,
        private readonly SeriesWriters $writers,
        private readonly MediaServerPause $pause,
        private readonly ?ConnectionReach $reach = null,
    ) {}

    public function create(): MetadataLockRun
    {
        $servers = new LockServers($this->services, $this->connections, $this->cache, $this->serverFactory, $this->pause, $this->reach);

        return new MetadataLockRun(
            $servers,
            $this->targets,
            $this->lockPlanner,
            $this->unlockPlanner,
            new LockWriter($this->records, $servers, $this->resultHandler),
            $this->records,
            $this->resultHandler,
            $this->writers,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\ResultHandler;

/**
 * Reads which server each media server connection reaches from the ids Tabularr recorded, at
 * each call, because an identity refresh in another process can record one at any time. When
 * the ids cannot be read, each connection is counted by its address.
 */
class ServerKeyReader
{
    public function __construct(
        private readonly ConnectionRegistry $connections,
        private readonly ConnectionRepository $repository,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function current(): ServerKeys
    {
        $mediaServers = array_values(array_filter(
            $this->connections->getConnections(),
            static fn($connection): bool => ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer,
        ));
        if ($mediaServers === []) {
            return ServerKeys::byAddress();
        }
        $ids = $this->repository->serverIdsByConfigKey()->log($this->resultHandler, __METHOD__);

        return ServerKeys::group($mediaServers, $this->connections->buildConnectionBaseUrl(...), $ids->isSuccess() ? $ids->getValue() : []);
    }
}

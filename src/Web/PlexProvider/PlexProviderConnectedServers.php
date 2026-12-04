<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\ResultHandler;

/**
 * The ids of the servers Tabularr has a connection to, which keep their lines of Last Asked
 * however many other names callers of the address give.
 *
 * Each id is the one the server answered with when a sync or a check last asked it, which the
 * connection's row keeps, so reading them asks no server. A server that was never asked has no
 * id yet and is left out.
 */
final readonly class PlexProviderConnectedServers
{
    public function __construct(
        private PlexProviderServers $servers,
        private ConnectionRepository $repository,
        private ResultHandler $resultHandler,
    ) {}

    /** @return list<string> */
    public function ids(): array
    {
        return array_values($this->idsByConnection());
    }

    /**
     * The ID of each connected server by its connection's key, which tells two servers at one address
     * apart, see {@see PlexProviderCallers}.
     *
     * @return array<string, string>
     */
    public function idsByConnection(): array
    {
        $recorded = $this->repository->serverIdsByConfigKey()->log($this->resultHandler, __METHOD__);
        if ($recorded->isFailure()) {
            return [];
        }
        $ids = [];
        foreach ($this->servers->all() as $connection) {
            $id = $recorded->getValue()[$connection->id] ?? '';
            if ($id !== '') {
                $ids[$connection->id] = $id;
            }
        }

        return $ids;
    }
}

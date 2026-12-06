<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaServer\MediaServerPause;

/**
 * Opens the media servers of one run, and says whether the run may still write to one.
 *
 * One run uses one of these, because it keeps what each connection was when the run met it.
 */
class LockServers
{
    /** @var array<string, LockServer> by connection */
    private array $open = [];

    public function __construct(
        private readonly MediaServerMetadataLocksRegistry $services,
        private readonly ConnectionRegistry $connections,
        private readonly VersionedCache $cache,
        private readonly LockServerFactory $factory,
        private readonly MediaServerPause $pause,
    ) {}

    /** @return list<string> the connection types that have field locks */
    public function types(): array
    {
        return $this->services->types();
    }

    /**
     * The server of a connection, or null for one that is off or whose type has no locks.
     *
     * @return Result<LockServer|null>
     */
    public function open(string $key, int $connectionId): Result
    {
        if (isset($this->open[$key])) {
            return Result::successWithObject($this->open[$key], '', LogLevel::Debug);
        }
        $connection = $this->connections->getConnection($key);
        $service = $connection === null ? null : $this->services->forType($connection->type);
        $baseUrl = $connection === null ? '' : $this->connections->buildConnectionBaseUrl($connection);
        if ($connection === null || $service === null || $baseUrl === '' || !$connection->enabled || !$connection->hasUsableApiKey()) {
            /** @var Result<LockServer|null> */
            return Result::success('', LogLevel::Debug);
        }
        $id = $service->serverId($connection, $baseUrl);
        if ($id->isFailure()) {
            return Result::dependencyFailure(LogText::name($connection->name) . ' did not answer.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($id);
        }
        $this->open[$key] = $this->factory->create($service, $connection, $baseUrl, $connectionId, $id->getValue());

        return Result::successWithObject($this->open[$key], '', LogLevel::Debug);
    }

    /** Whether the connection permitted the locks when this run met it. */
    public static function allowed(LockServer $server): bool
    {
        return $server->connection->allows(ConnectionChange::MetadataLocks);
    }

    /** Why the run may not go on to write, '' while it may: the settings as they are now, or a paused connection. */
    public function withdrawn(LockServer $server): string
    {
        $this->cache->beginRequest();
        $began = $server->connection;
        $now = $this->connections->getConnection($began->id);

        return match (true) {
            $now === null || !$now->enabled => $began->name . ' is off or no longer connected.',
            self::target($now) !== self::target($began) => $now->name . ' was changed while the task ran.',
            !$now->allows(ConnectionChange::MetadataLocks) => ConnectionChange::MetadataLocks->isOffIn($now),
            default => $this->pause->reason($server->connectionId, $now->name),
        };
    }

    /** @return list<mixed> */
    private static function target(Connection $connection): array
    {
        return [$connection->address, $connection->port, $connection->ssl, $connection->baseUrl, $connection->apiKey];
    }
}

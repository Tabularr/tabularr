<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionsNotRead;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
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

    /** The servers this run could not read, made when the run first opens one. */
    private ?ConnectionsNotRead $notRead = null;

    public function __construct(
        private readonly MediaServerMetadataLocksRegistry $services,
        private readonly ConnectionRegistry $connections,
        private readonly VersionedCache $cache,
        private readonly LockServerFactory $factory,
        private readonly MediaServerPause $pause,
        private readonly ?ConnectionReach $reach = null,
    ) {}

    /**
     * The servers this run could not read: one that did not answer, which is asked nothing more in
     * the run, and one the connection monitor holds unavailable, which is asked nothing. Null where
     * no connection monitor is asked.
     */
    public function notRead(): ?ConnectionsNotRead
    {
        return $this->notRead ??= $this->reach?->notRead();
    }

    /** The run's problem when it is only servers it could not read, as {@see ConnectionReach::onlyOutages()} answers it. */
    public function onlyOutages(): ?OnlyConnectionOutages
    {
        return $this->notRead === null ? null : $this->reach?->onlyOutages($this->notRead);
    }

    /** The name a person gave the connection by this config key, or the key when it has none. */
    public function nameOf(string $key): string
    {
        $connection = $this->connections->getConnection($key);

        return $connection === null || $connection->name === '' ? $key : $connection->name;
    }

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
        // A server that did not answer earlier in the run, or that the connection monitor holds
        // unavailable, is asked nothing, and the series says why in the words the run's message
        // leads with. The message names the server once, so each series writes its reason only
        // in the task log.
        $notRead = $this->notRead();
        if ($notRead !== null && ($notRead->has($connection->id) || $this->reach?->heldUnavailable($connection, $notRead) === true)) {
            return Result::dependencyFailure($notRead->briefly($connection->id), LogLevel::Debug)
                ->withFailureReason(LockRefusal::NotAsked)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $id = $service->serverId($connection, $baseUrl);
        if ($id->isFailure()) {
            $failure = ConnectionFailure::of($id);
            if ($failure !== null) {
                $notRead?->failed($connection, $failure);
            }

            return ConnectionFailure::readFailure($connection, $id, LogCategory::forClass(self::class));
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

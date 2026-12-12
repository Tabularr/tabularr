<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * The libraries of each media server whose agent has the app's provider as its primary provider.
 *
 * The verdict is kept on the connection each time the server's libraries are read: by a sync, by Add to
 * Plex once it has given libraries their agent, and by Restore Watch History, which reads the server
 * itself before it writes. The library list of the Add to Plex dialog only reads and keeps nothing.
 * Settings, Status reads the kept verdict, because a health check may not call a server. A library
 * that newly has the app as its primary provider is a warning line, which the Events page shows, and
 * one that moves back is an info line.
 */
class ProviderPrimaryLibraries
{
    public function __construct(
        private readonly ConnectionRegistry $connections,
        private readonly ConnectionRepository $repository,
        private readonly MediaServerProviderSetups $setups,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Reads the server now, keeps what it found, and answers the titles.
     *
     * @return Result<list<string>>
     */
    public function read(Connection $connection): Result
    {
        $setup = $this->setups->forType($connection->type);
        if ($setup === null) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $titles = $setup->providerPrimary($connection, $this->connections->buildConnectionBaseUrl($connection));
        if ($titles->isSuccess()) {
            $this->record($connection, $titles->getValue());
        }

        return $titles;
    }

    /**
     * Keeps the titles a reading of the server found, and says what changed since the last one.
     *
     * @param list<string> $titles
     */
    public function record(Connection $connection, array $titles): void
    {
        $id = $this->repository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($id->isFailure()) {
            return;
        }
        $titles = array_values(array_unique($titles));
        $before = $this->held()[$connection->id] ?? [];
        $name = $connection->name !== '' ? $connection->name : $connection->id;
        $category = LogCategory::forClass(self::class);
        foreach (array_diff($titles, $before) as $title) {
            Result::success(ProviderPrimaryWords::warning($name, [$title]), LogLevel::Warning)->withCategory($category)->log($this->resultHandler, __METHOD__);
        }
        foreach (array_diff($before, $titles) as $title) {
            Result::success(ProviderPrimaryWords::movedBack($name, $title))->withCategory($category)->log($this->resultHandler, __METHOD__);
        }
        if ($titles !== $before) {
            $this->repository->mergeProperties($id->getValue(), [ConnectionProperty::ProviderPrimaryLibraries->value => $titles === [] ? null : $titles])
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The kept titles by connection key, for the connections that have any, and none when the
     * record does not read.
     *
     * @return array<string, list<string>>
     */
    public function held(): array
    {
        return $this->heldIfRead() ?? [];
    }

    /**
     * The kept titles by connection key, for the connections that have any, or null when the
     * record does not read, which the health check tells from none.
     *
     * @return array<string, list<string>>|null
     */
    public function heldIfRead(): ?array
    {
        $held = $this->repository->propertyByConfigKey(ConnectionProperty::ProviderPrimaryLibraries)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return null;
        }

        return array_filter(array_map(Cast::toNonEmptyStringList(...), $held->getValue()), static fn(array $titles): bool => $titles !== []);
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/** The media server connections whose watch history can be saved and restored. */
final class WatchHistoryServers
{
    public function __construct(
        private readonly MediaServerWatchHistories $histories,
        private readonly ConnectionRegistry $connections,
        private readonly ConnectionRepository $repository,
        private readonly WatchHistoryReach $reach,
    ) {}

    /** @return list<Connection> every enabled one that can be asked */
    public function all(): array
    {
        return $this->reach->usable();
    }

    /** Why no watch history can be saved now, or '' when a server can be asked. */
    public function unavailableReason(): string
    {
        return $this->reach->unavailableReason();
    }

    /**
     * The same connections by row id, which a task names them with.
     *
     * A connection whose row cannot be read, or has no row, which takes a database out of step
     * with config.json, fails with a sentence a person reads, because a server the dialog left out
     * without a word would read as no media server at all.
     *
     * @return Result<array<int, Connection>>
     */
    public function rows(): Result
    {
        $rows = [];
        foreach ($this->all() as $connection) {
            $id = $this->repository->getIdByConfigKey($connection->id);
            if ($id->isFailure()) {
                return Result::databaseFailure('Tabularr could not read the connection ' . LogText::name($connection->name) . NameMark::fromStars(' from its database, and the *Events* page says why.'))
                    ->withFailureReason(MessageAudience::Reader)->withCause($id)->withCategory(LogCategory::forClass(self::class));
            }
            if ($id->getValue() <= 0) {
                return Result::databaseFailure('Tabularr could not find the connection ' . LogText::name($connection->name) . ' in its database. Saving ' . LogText::name($connection->name) . ' again on the ' . NameMark::of(SettingsPath::Connections->value) . ' page writes it there.', LogLevel::Warning)
                    ->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
            }
            $rows[$id->getValue()] = $connection;
        }

        return Result::successWithArray($rows);
    }

    /** The connection of this key, whether or not it can be asked now. */
    public function find(string $key): ?Connection
    {
        $connection = $this->connections->getConnection($key);

        return $connection !== null && $this->histories->forType($connection->type) !== null ? $connection : null;
    }

    /**
     * The connections of these row ids, every one when none is given. One that has gone, is off, or
     * is no media server is an error, because leaving it out would look like a save of it.
     *
     * @param list<int> $ids
     * @return Result<list<Connection>>
     */
    public function ofRows(array $ids): Result
    {
        $chosen = [];
        foreach ($ids as $id) {
            $row = $this->repository->resolveById($id);
            if ($row->isFailure()) {
                return $row;
            }
            $key = $row->getValue()['config_key'] ?? '';
            $connection = array_find($this->all(), static fn(Connection $connection): bool => $connection->id === $key);
            if ($connection === null) {
                $name = $this->connections->getConnection($key)->name ?? 'Connection ' . $id;

                return Result::invalidArgumentFailure(LogText::name($name) . ' is off, deleted, or not a media server.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            $chosen[] = $connection;
        }

        return Result::successWithArray($ids === [] ? $this->all() : $chosen);
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerPause;
use App\MediaServer\Notify\RescanConnections;
use App\MediaServer\Notify\ServerKeyReader;
use App\MediaServer\Notify\ServerKeys;

/**
 * The media servers asked to read a title's NFO files: those whose library path holds the title, that
 * take this app's changes by their Scan Requests choice, and whose type has a reader.
 */
class NfoReadServers
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly RescanConnections $rescanConnections,
        private readonly ConnectionRegistry $connections,
        private readonly MediaServerNfoReaders $readers,
        private readonly MediaServerPause $pause,
        private readonly ServerKeyReader $serverKeys,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** @return list<Connection> */
    public function covering(string $titlePath): array
    {
        return array_values(array_filter(
            $this->rescanConnections->covering([$titlePath], mediaManagers: false),
            fn(Connection $connection): bool => $connection->scanRequests->includesAppChanges() && $this->readers->forType($connection->type) !== null,
        ));
    }

    /** Which server each connection reaches, as the notify requests count it, read once for a pass. */
    public function keys(): ServerKeys
    {
        return $this->serverKeys->current();
    }

    /**
     * The server a connection reaches, so two connections to one server ask it once and its
     * requests keep one gap with the notify requests.
     */
    public function serverOf(Connection $connection, ServerKeys $keys): string
    {
        return $keys->of($connection, $this->connections->buildConnectionBaseUrl($connection));
    }

    public function baseUrl(Connection $connection): string
    {
        return $this->connections->buildConnectionBaseUrl($connection);
    }

    public function connection(string $id): ?Connection
    {
        return $this->connections->getConnection($id);
    }

    public function readerFor(Connection $connection): ?MediaServerNfoReader
    {
        return $this->readers->forType($connection->type);
    }

    /**
     * What the connection's server holds of the title, by its own ids. A title matched to another work
     * is not the title. A paused connection answers why, and is asked again later as one that did not answer.
     *
     * @return Result<list<array{library: string, id: string}>>
     */
    public function items(int $titleId, string $connectionId): Result
    {
        if ($titleId <= 0) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $connection = $this->connections->getConnection($connectionId);
        $paused = $connection === null ? '' : $this->pause->reasonForKey($connectionId, $connection->name);
        if ($paused !== '') {
            return Result::dependencyFailure($paused, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $this->runner->fetchAll(
            "SELECT DISTINCT COALESCE(s.remote_library_id, '') AS library, s.remote_id
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND c.deleted_at IS NULL
              WHERE s.media_title_id = :title AND c.config_key = :connection AND s.matched_another_work = 0
                AND s.remote_id IS NOT NULL AND s.remote_id <> ''
              ORDER BY s.remote_id",
            [':title' => [$titleId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_TEXT]],
            'nfo read items',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'library' => RowCast::string($row['library'] ?? null),
            'id'      => RowCast::string($row['remote_id'] ?? null),
        ], $rows->getValue()), '', LogLevel::Debug);
    }
}

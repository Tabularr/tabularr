<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerReadPace;

/**
 * `runtime.mediamanager_read_paces`, the pace each Lidarr connection's last pass that walked
 * artists measured, which a scan's bar prices that connection's owed reads by. The pace is data
 * the app makes about itself and can measure again, so it lives in runtime.db.
 */
class MediaManagerReadPaceRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<int> */
    public function save(int $connectionId, MediaManagerReadPace $pace, int $measuredAt): Result
    {
        return $this->runner->execute(
            'INSERT INTO "runtime"."mediamanager_read_paces" (connection_id, artist_microseconds, album_microseconds, artist_list_microseconds, measured_at)
             VALUES (:connection_id, :artist, :album, :list, :measured_at)
             ON CONFLICT(connection_id) DO UPDATE SET artist_microseconds = excluded.artist_microseconds,
                 album_microseconds = excluded.album_microseconds,
                 artist_list_microseconds = excluded.artist_list_microseconds,
                 measured_at = excluded.measured_at',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':artist' => [$pace->artistMicroseconds, SQLITE3_INTEGER],
                ':album' => [$pace->albumMicroseconds, SQLITE3_INTEGER],
                ':list' => [$pace->artistListMicroseconds, SQLITE3_INTEGER],
                ':measured_at' => [$measuredAt, SQLITE3_INTEGER],
            ],
            'keep a media manager connection\'s read pace',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The stored pace of each of `$connectionIds` that has one, keyed by connection id.
     *
     * @param list<int> $connectionIds
     * @return Result<array<int, MediaManagerReadPace>>
     */
    public function find(array $connectionIds): Result
    {
        $connectionIds = array_values(array_unique($connectionIds));
        if ($connectionIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlFragment::inList('connection_id', $connectionIds, new SqlPlaceholderAllocator());
        $fetch = $this->runner->fetchAll(
            'SELECT connection_id, artist_microseconds, album_microseconds, artist_list_microseconds
             FROM "runtime"."mediamanager_read_paces" WHERE ' . $in->sql,
            $in->bindings,
            'read media manager connections\' read paces',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $paces = [];
        foreach ($fetch->getValue() as $row) {
            $paces[RowCast::int($row['connection_id'] ?? null)] = new MediaManagerReadPace(
                RowCast::int($row['artist_microseconds'] ?? null),
                RowCast::int($row['album_microseconds'] ?? null),
                RowCast::int($row['artist_list_microseconds'] ?? null),
            );
        }

        return Result::successWithArray($paces, 'Read paces read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

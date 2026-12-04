<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The media-server connections whose last full sync matched no file, in
 * `runtime.mediaserver_unmatched_syncs`.
 *
 * The sync writes the verdict and {@see \App\MediaServer\Health\MediaServerNoMatchHealthCheck}
 * reads it, because the comparison needs the server's library list and a health check may not
 * call a server. A sync that matches any file clears the row. The rows live in runtime.db,
 * because the app produces them and the next full sync writes them again.
 */
class MediaServerUnmatchedSyncRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records that a full sync of the connection matched no file. A repeat keeps
     * `first_seen_at`, because it is the same fault continuing.
     *
     * @return Result<int>
     */
    public function recordMiss(string $connectionKey, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."mediaserver_unmatched_syncs" (connection_config_key, first_seen_at, last_seen_at)
             VALUES (:key, :now, :now)
             ON CONFLICT(connection_config_key) DO UPDATE SET last_seen_at = excluded.last_seen_at',
            [
                ':key' => [$connectionKey, SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_TEXT],
            ],
            'recordMiss',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Removes the connection's row, after a sync that matched a file or had nothing to compare.
     *
     * @return Result<int>
     */
    public function clear(string $connectionKey): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."mediaserver_unmatched_syncs" WHERE connection_config_key = :key',
            [':key' => [$connectionKey, SQLITE3_TEXT]],
            'clear',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every recorded connection key, as `key => first_seen_at`. The table holds one row per
     * media-server connection at most, so the whole of it is one small read.
     *
     * @return Result<array<string, string>>
     */
    public function listMisses(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT connection_config_key, first_seen_at FROM "runtime"."mediaserver_unmatched_syncs" ORDER BY connection_config_key',
            [],
            'listMisses',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $misses = [];
        foreach ($fetchResult->getValue() as $row) {
            $key = RowCast::string($row['connection_config_key'] ?? null);
            if ($key !== '') {
                $misses[$key] = RowCast::string($row['first_seen_at'] ?? null);
            }
        }

        return Result::successWithArray(
            $misses,
            'Unmatched media server syncs loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}

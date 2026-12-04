<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Records the files a scan changed that a media server had not listed yet. */
final class R22MediaServerPendingReads implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 22;
    }
    public function describe(): string
    {
        return 'Recording the files a media server has yet to list';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_pending_reads" (
                connection_id INTEGER NOT NULL,
                media_file_id INTEGER NOT NULL,
                title_path    TEXT    NOT NULL,
                recorded_at   TEXT    NOT NULL,
                reads         INTEGER NOT NULL DEFAULT 0,
                next_read_at  TEXT    NOT NULL,
                PRIMARY KEY (connection_id, media_file_id)
            ) WITHOUT ROWID')) {
            return Result::databaseFailure('Cannot create media-server pending reads: ' . $main->lastErrorMsg());
        }
        if (!$main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_pending_reads_next
                ON mediaserver_pending_reads(next_read_at)')) {
            return Result::databaseFailure('Cannot index media-server pending reads: ' . $main->lastErrorMsg());
        }
        return Result::success('Media-server pending reads prepared.', LogLevel::Debug);
    }
}

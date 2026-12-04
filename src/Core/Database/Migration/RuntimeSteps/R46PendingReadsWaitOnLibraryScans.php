<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Lets a pending media-server read wait on its library's next scan instead of the clock. */
final class R46PendingReadsWaitOnLibraryScans implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 46;
    }

    public function describe(): string
    {
        return 'Letting pending media-server reads wait on a library scan';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A runtime.db that never had the table gains it, columns and index included, from the
        // schema sweep that follows the steps.
        if ((int) $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'mediaserver_pending_reads'") === 0) {
            return Result::success('No pending media-server reads table to change.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        foreach (['remote_library_id', 'library_mark'] as $column) {
            if (!$ddl->addColumnIfMissing($main, 'mediaserver_pending_reads', $column, 'TEXT')) {
                return Result::databaseFailure('Could not add runtime.mediaserver_pending_reads.' . $column . ': ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        if (!$main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_mediaserver_pending_reads_library
                ON mediaserver_pending_reads(connection_id, remote_library_id) WHERE remote_library_id IS NOT NULL')) {
            return Result::databaseFailure('Could not index runtime.mediaserver_pending_reads by library: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Pending media-server reads can wait on a library scan.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}

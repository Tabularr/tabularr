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

/**
 * Adds `unfinished_since` to `runtime.media_file_owed_sidecar_moves`, the Unix time at which a run
 * first found that it could not finish a row, because the video's folder could not be listed or a
 * sidecar could not be moved, so a row whose folder is gone for good is dropped 30 days later
 * rather than looked at by every run. Every row starts at 0, which means that no run has found
 * that yet, so a row of a share that is away now gets its 30 days from the next run on.
 */
final class R91OwedSidecarMovesUnfinishedSince implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 91;
    }

    public function describe(): string
    {
        return 'Noting since when the sidecars a stopped run left behind could not be moved';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->addColumnIfMissing($main, 'media_file_owed_sidecar_moves', 'unfinished_since', 'INTEGER NOT NULL DEFAULT 0')) {
            return Result::databaseFailure('Could not add unfinished_since to the table of the sidecars owed a move: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('runtime.media_file_owed_sidecar_moves has unfinished_since.', LogLevel::Debug)->withCategory($category);
    }
}

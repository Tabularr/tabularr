<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Creates `runtime.media_file_owed_sidecar_moves`, where a task writes down the sidecars it is about
 * to rename or move with a video before the video moves, so that the next run brings the sidecars of
 * a run that was stopped between the video and its sidecars to the video. It starts empty, so the
 * sidecars a run stopped before this version left behind stay where they are.
 */
final class R90OwedSidecarMoves implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 90;
    }

    public function describe(): string
    {
        return 'Writing down the sidecars that follow a renamed video, so a stopped run cannot leave them behind';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::owedSidecarMoveStatements() as $sql) {
            /* sql-identifier: owedSidecarMoveStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the sidecars owed a move: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.media_file_owed_sidecar_moves is ready.', LogLevel::Debug)->withCategory($category);
    }
}

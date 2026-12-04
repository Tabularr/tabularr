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
 * Creates `runtime.task_track_edit_left_states`, where Edit Tracks remembers how a run from a schedule
 * or a trigger left a file whose presets would change it again at every run, so a later run skips
 * that file. It starts empty, so each such file is changed once more after the step and skipped
 * from then on.
 */
final class R89TrackEditLeftStates implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 89;
    }

    public function describe(): string
    {
        return 'Remembering how Edit Tracks left a file that its presets would change at every run';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::trackEditLeftStateStatements() as $sql) {
            /* sql-identifier: trackEditLeftStateStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the tracks Edit Tracks left: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.task_track_edit_left_states is ready.', LogLevel::Debug)->withCategory($category);
    }
}

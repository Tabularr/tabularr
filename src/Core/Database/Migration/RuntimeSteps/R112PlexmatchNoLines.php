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
 * Creates `runtime.mediaserver_plexmatch_no_lines`, which keeps the series a run of Write .plexmatch
 * Files found no line for, so their cards show the button off with the cause until a sync changes
 * what Plex shows of them. The table starts empty, because a run before the step kept nothing.
 */
final class R112PlexmatchNoLines implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 112;
    }

    public function describe(): string
    {
        return 'Keeping the series a .plexmatch run found no line for';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::plexmatchNoLineStatements() as $sql) {
            /* sql-identifier: plexmatchNoLineStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the series a .plexmatch run found no line for: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_plexmatch_no_lines is ready.', LogLevel::Debug)->withCategory($category);
    }
}

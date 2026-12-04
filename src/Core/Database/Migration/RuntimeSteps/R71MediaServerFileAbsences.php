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
 * Creates `runtime.mediaserver_file_absences`, the files a proven filtered walk of a Jellyfin or
 * Emby library found the server had not scanned yet, so that file sends no later walk to the full
 * walk until the server lists it. It starts empty, so each such file proves its absence again at
 * the next walk.
 */
final class R71MediaServerFileAbsences implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 71;
    }

    public function describe(): string
    {
        return 'Keeping the files a media server has not scanned yet';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::mediaServerFileAbsenceStatements() as $sql) {
            /* sql-identifier: mediaServerFileAbsenceStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.mediaserver_file_absences: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_file_absences is ready.', LogLevel::Debug)->withCategory($category);
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v368 to v369: makes `job_held_folders`, where a run that moves files writes each folder before it
 * touches it, so a library scan leaves the folder until the run is done with it, see
 * {@see CurrentSchema::JOB_HELD_FOLDERS}. No run works while a database is updated, so the table
 * starts empty.
 */
final class V369RunHeldFolders implements MigrationStep
{
    public function targetVersion(): int
    {
        return 369;
    }

    public function describe(): string
    {
        return 'Adding the table of the folders a running move holds';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::JOB_HELD_FOLDERS as $sql) {
            /* sql-identifier: JOB_HELD_FOLDERS holds only literal DDL */
            if (!$db->exec($sql)) {
                return Result::databaseFailure('Could not create the table of held folders: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The table of held folders is there.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

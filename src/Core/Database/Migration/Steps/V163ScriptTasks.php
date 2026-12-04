<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * Adds `script_tasks`, one row per file the data root's tasks folder has held. An existing
 * install starts with no row.
 */
final class V163ScriptTasks implements MigrationStep
{
    public function targetVersion(): int
    {
        return 163;
    }

    public function describe(): string
    {
        return 'Adding the table of script task files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::scriptTaskStatements() as $sql) {
            /* sql-identifier: scriptTaskStatements() returns only literal DDL */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create the script task table: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The script task table is present.')->withCategory(LogCategory::forClass(self::class));
    }
}

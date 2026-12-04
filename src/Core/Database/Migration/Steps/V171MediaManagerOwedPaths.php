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
 * v170 to v171: creates `mediamanager_owed_paths`, which holds the new folder of a moved title
 * until Sonarr or Radarr answers and takes it.
 */
final class V171MediaManagerOwedPaths implements MigrationStep
{
    public function targetVersion(): int
    {
        return 171;
    }

    public function describe(): string
    {
        return 'Holding the new folder of a moved title until Sonarr or Radarr takes it';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: CurrentSchema returns a literal */
        if (!$db->exec(CurrentSchema::mediaManagerOwedPathsDdl())) {
            return Result::databaseFailure('Could not create mediamanager_owed_paths: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Owed folder table ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/** Stores deferred files separately within each run's skipped count. */
final class V141JobDeferredCount implements MigrationStep
{
    public function targetVersion(): int
    {
        return 141;
    }

    public function describe(): string
    {
        return 'Adding the deferred file count to task runs';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'result_deferred', 'INTEGER NOT NULL DEFAULT 0');
        if (!$ddl->columnExists('jobs', 'result_deferred')) {
            return Result::databaseFailure('Could not add the deferred file count: ' . $db->lastErrorMsg());
        }
        return Result::success('Deferred file counts are present.');
    }
}

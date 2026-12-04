<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/** Stores why a failed job failed when the cause lies outside this machine. */
final class V124JobFailureCause implements MigrationStep
{
    public function targetVersion(): int
    {
        return 124;
    }

    public function describe(): string
    {
        return 'Adding the failure cause of a job';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'failure_cause', 'TEXT');
        if (!$ddl->columnExists('jobs', 'failure_cause')) {
            return Result::databaseFailure('Could not add the job failure cause: ' . $db->lastErrorMsg());
        }

        return Result::success('The job failure cause is present.');
    }
}

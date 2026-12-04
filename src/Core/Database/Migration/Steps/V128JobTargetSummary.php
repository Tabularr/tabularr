<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/** Stores a task target summary independently of its execution options. */
final class V128JobTargetSummary implements MigrationStep
{
    public function targetVersion(): int
    {
        return 128;
    }

    public function describe(): string
    {
        return 'Adding the target summary of a job';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'target_summary', 'TEXT');
        if (!$ddl->columnExists('jobs', 'target_summary')) {
            return Result::databaseFailure('Could not add the job target summary: ' . $db->lastErrorMsg());
        }

        return Result::success('The job target summary is present.');
    }
}

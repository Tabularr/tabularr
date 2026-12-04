<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * Adds the result profile, words and layout a run stores at launch.
 *
 * An existing run keeps null, because the words it ran with were never recorded. It reads its
 * task's current words until the jobs pruner removes it.
 */
final class V147JobResultSnapshots implements MigrationStep
{
    public function targetVersion(): int
    {
        return 147;
    }

    public function describe(): string
    {
        return 'Adding the result words and layout each task run keeps';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'result_snapshot_json', 'TEXT');
        if (!$ddl->columnExists('jobs', 'result_snapshot_json')) {
            return Result::databaseFailure('Could not add the result snapshot: ' . $db->lastErrorMsg());
        }
        return Result::success('Result snapshots are present.');
    }
}

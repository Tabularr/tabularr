<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/** Stores active job deadlines and their resolved stop reasons. */
final class V111JobDeadlines implements MigrationStep
{
    public function targetVersion(): int
    {
        return 111;
    }

    public function describe(): string
    {
        return 'Adding active job deadlines';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (['deadline_at', 'deadline_reason'] as $column) {
            $ddl->addColumnIfMissing('jobs', $column, 'TEXT');
            if (!$ddl->columnExists('jobs', $column)) {
                return Result::databaseFailure('Could not add job deadline: ' . $db->lastErrorMsg());
            }
        }
        return Result::success('Job deadlines are present.');
    }
}

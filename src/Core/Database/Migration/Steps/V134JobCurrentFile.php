<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v133 to v134: adds the file in flight to `jobs`.
 *
 * `current_media_file_id` names the file a running job is processing, so the task monitor
 * reads that row as Processing. It arrives empty and is cleared when the job finishes.
 */
final class V134JobCurrentFile implements MigrationStep
{
    public function targetVersion(): int
    {
        return 134;
    }

    public function describe(): string
    {
        return 'Adding the file a job is processing';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'current_media_file_id', 'INTEGER');
        if (!$ddl->columnExists('jobs', 'current_media_file_id')) {
            return Result::databaseFailure('Could not add jobs.current_media_file_id: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Jobs carry the file in flight.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

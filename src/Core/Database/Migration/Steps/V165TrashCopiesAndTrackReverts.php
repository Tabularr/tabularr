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
 * v164 to v165: creates `task_trash_copies` and `task_track_reverts`, the records of a task
 * run's backup copies and of an in-place track edit's old properties. Both lived in
 * runtime.db, which the app may lose. `R38TrashRecordsToMain` copies the rows across once
 * runtime.db attaches.
 */
final class V165TrashCopiesAndTrackReverts implements MigrationStep
{
    public function targetVersion(): int
    {
        return 165;
    }

    public function describe(): string
    {
        return 'Keeping the trash copies and track edit records in the main database';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach ([CurrentSchema::taskTrashCopiesDdl(), CurrentSchema::taskTrackRevertsDdl()] as $sql) {
            /* sql-identifier: CurrentSchema returns a literal */
            if (!$db->exec($sql)) {
                return Result::databaseFailure('Could not create the task record tables: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Task record tables ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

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
 * v241 to v242: creates `media_owed_trash_records`, the record of a move into the trash written
 * before the move, and the triggers that delete it once a ledger records the copy. It adds a
 * table and changes no existing row.
 */
final class V242OwedTrashRecords implements MigrationStep
{
    public function targetVersion(): int
    {
        return 242;
    }

    public function describe(): string
    {
        return 'Recording each move into the trash before the file moves';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: CurrentSchema returns a literal */
        if (!$db->exec(CurrentSchema::mediaOwedTrashRecordsDdl())) {
            return Result::databaseFailure('Could not create the owed trash record table: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Owed trash record table ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

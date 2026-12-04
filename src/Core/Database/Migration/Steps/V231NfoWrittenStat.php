<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** v230 to v231: a scan finds the NFO files Tabularr wrote by their size and time where they moved. */
final class V231NfoWrittenStat implements MigrationStep
{
    public function targetVersion(): int
    {
        return 231;
    }

    public function describe(): string
    {
        return 'Finding the NFO files Tabularr wrote where they moved';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: a literal of NfoSchema */
        if ($db->exec(NfoSchema::WRITTEN_STAT_INDEX) === false) {
            return Result::databaseFailure('Could not index the NFO files Tabularr wrote: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The NFO files Tabularr wrote are found where they moved.', LogLevel::Debug);
    }
}

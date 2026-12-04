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
 * v223 to v224: a run's deadline is a reading of the machine's steady clock rather than a time of
 * day, so a clock that jumps stops no run. The old column goes, and no run is under way while a
 * migration holds the database.
 */
final class V224JobDeadlineClock implements MigrationStep
{
    public function targetVersion(): int
    {
        return 224;
    }

    public function describe(): string
    {
        return 'Holding a run\'s deadline on the steady clock';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'deadline_clock', 'INTEGER');
        if ($ddl->columnExists('jobs', 'deadline_at') && $db->exec('ALTER TABLE jobs DROP COLUMN deadline_at') === false) {
            return Result::databaseFailure('Could not drop the old run deadline: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Run deadlines moved to the steady clock.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

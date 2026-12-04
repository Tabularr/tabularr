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
 * v107 to v108: a schedule records whether its interval is fixed or automatic.
 *
 * The two scan-and-update system rows switch to automatic, and `jobs` gains the index the
 * schedule history read seeks on. See docs/SCHEDULING.md "Automatic intervals".
 */
final class V108ScheduleIntervalMode implements MigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 108;
    }

    public function describe(): string
    {
        return 'Adding automatic schedule intervals';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('schedules', 'interval_mode')
            && !$db->exec("ALTER TABLE schedules ADD COLUMN interval_mode TEXT NOT NULL DEFAULT 'fixed' CHECK (interval_mode IN ('fixed', 'automatic'))")) {
            return Result::databaseFailure('Could not add the schedule interval mode: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_schedule ON jobs(schedule_id, id)')) {
            return Result::databaseFailure('Could not index schedule history: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$db->exec("UPDATE schedules SET interval_mode = 'automatic' WHERE kind = 'system' AND system_key IN ('scan-and-update', 'deep-scan-and-update')")) {
            return Result::databaseFailure('Could not enable automatic scan intervals: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        return Result::success('Automatic schedule intervals added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}

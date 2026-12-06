<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v249 to v250: a schedule can run weekly on picked weekdays or monthly on a day of the month,
 * and an every-N-days schedule counts its days from a start date, so `schedules` gains
 * `run_days` and `start_date`.
 *
 * Four seeded schedules move to their new days when they still hold the cadence they were
 * seeded with, because a person who never changed them never chose the day they ran on: that
 * was the day the row happened to be created, or the day of the last restart. Optimize Databases
 * at every 7 days at 07:00 becomes every Monday at 00:30, Scan & Update at every 7 days at 03:00
 * or at Automatic at 03:00 becomes every Monday at 03:00, Deep Scan & Update at every 30 days at
 * 05:00 or at Automatic at 05:00 becomes the 1st of each month at 05:00, and Back Up Database at
 * every 3 days at 01:00 counts its days from 2026-01-01. Version 108 set both scans to Automatic
 * on every install, so Automatic at its seeded time is the seeded cadence too.
 *
 * A moved row's due time is left empty, because its next run depends on the Timezone setting,
 * which this step cannot read. {@see \App\Scheduling\ScheduleSeeder} works it out from now on its
 * first pass, before the scheduler reads a due time, so no run from before the move is made up.
 * Every other row keeps its cadence and its due time, and the seeder gives an every-N-days row
 * the local date of its next run as its start date, so it keeps running on the days it runs on.
 */
final class V250ScheduleCalendarDays implements MigrationStep
{
    /** The date every install's backup counts its three days from, as the seeder seeds it. */
    private const string BACKUP_START_DATE = '2026-01-01';

    public function targetVersion(): int
    {
        return 250;
    }

    public function describe(): string
    {
        return 'Letting schedules run on weekdays or a day of the month, and moving the seeded schedules that were never changed to their fixed days';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (['run_days', 'start_date'] as $column) {
            if (!$ddl->addColumnIfMissing('schedules', $column, 'TEXT')) {
                return Result::databaseFailure('Could not add schedules.' . $column . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        $moves = [
            'Optimize Databases' => "UPDATE schedules
                SET interval_unit = 'weeks', interval_value = 1, run_days = '1', start_date = NULL,
                    anchor_time = '00:30', next_due_at = '', updated_at = CURRENT_TIMESTAMP
                WHERE kind = 'system' AND system_key = 'database-optimize'
                  AND interval_mode = 'fixed' AND interval_unit = 'days' AND interval_value = 7 AND anchor_time = '07:00'",
            'Scan & Update' => "UPDATE schedules
                SET interval_mode = 'fixed', interval_unit = 'weeks', interval_value = 1, run_days = '1', start_date = NULL,
                    next_due_at = '', updated_at = CURRENT_TIMESTAMP
                WHERE kind = 'system' AND system_key = 'scan-and-update' AND interval_unit = 'days' AND anchor_time = '03:00'
                  AND (interval_mode = 'automatic' OR interval_value = 7)",
            'Deep Scan & Update' => "UPDATE schedules
                SET interval_mode = 'fixed', interval_unit = 'months', interval_value = 1, run_days = '1', start_date = NULL,
                    next_due_at = '', updated_at = CURRENT_TIMESTAMP
                WHERE kind = 'system' AND system_key = 'deep-scan-and-update' AND interval_unit = 'days' AND anchor_time = '05:00'
                  AND (interval_mode = 'automatic' OR interval_value = 30)",
            'Back Up Database' => "UPDATE schedules
                SET start_date = '" . self::BACKUP_START_DATE . "', next_due_at = '', updated_at = CURRENT_TIMESTAMP
                WHERE kind = 'system' AND system_key = 'database-backup'
                  AND interval_mode = 'fixed' AND interval_unit = 'days' AND interval_value = 3 AND anchor_time = '01:00'
                  AND start_date IS NULL",
        ];
        $moved = [];
        foreach ($moves as $name => $sql) {
            /* sql-identifier: each statement above is a literal */
            if (!$db->exec($sql)) {
                return Result::databaseFailure('Could not move ' . LogText::name($name) . ' to its new days: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            if ($db->changes() > 0) {
                $moved[] = $name;
            }
        }
        if ($moved !== []) {
            $logger->verbose('Moved the seeded schedules to their fixed days: ' . implode(', ', $moved) . '.', LogCategory::forClass(self::class));
        }

        return Result::success('Schedule calendar days ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

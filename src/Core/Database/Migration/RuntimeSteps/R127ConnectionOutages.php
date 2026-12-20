<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Creates `runtime.connection_outages` and `runtime.job_awaited_outages`, and gives
 * `runtime.connection_health_states` the time of the last probe each connection answered, so a run
 * that met an outage before the connection monitor found it is told from a run that failed here.
 *
 * An available connection whose latest probe passed answered at that probe. One whose latest probe
 * failed answered at some later time than its state began, which is the earliest time known, so the
 * step takes that. A connection held unavailable gets its outage, from the time its state began, so
 * a run that meets it after the update is judged as one that met an outage found later is.
 */
final class R127ConnectionOutages implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 127;
    }

    public function describe(): string
    {
        return 'Keeping when each connection was unavailable, so that a run that only met such a time is not counted as a failed task';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::connectionOutageStatements() as $sql) {
            /* sql-identifier: connectionOutageStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the tables of the connection outages: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }
        if (!$ddl->columnExists($main, 'connection_health_states', 'status')) {
            return Result::success('The tables of the connection outages are ready, and no connection was watched yet.', LogLevel::Debug)->withCategory($category);
        }
        if (!$ddl->addColumnIfMissing($main, 'connection_health_states', 'last_answered_at', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.connection_health_states.last_answered_at: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $answered = $main->exec(
            "UPDATE \"runtime\".\"connection_health_states\"
                SET last_answered_at = CASE WHEN consecutive_failures = 0 THEN last_checked_at ELSE state_changed_at END
              WHERE status = 'available' AND last_answered_at IS NULL",
        );
        $held = $answered && $main->exec(
            "INSERT INTO \"runtime\".\"connection_outages\" (connection_config_key, fingerprint, answered_before, found_at)
             SELECT s.connection_config_key, s.fingerprint, '', COALESCE(s.state_changed_at, s.last_checked_at)
               FROM \"runtime\".\"connection_health_states\" s
              WHERE s.status IN ('unavailable', 'never_answered')
                AND NOT EXISTS (SELECT 1 FROM \"runtime\".\"connection_outages\" o
                                 WHERE o.connection_config_key = s.connection_config_key AND o.ended_at IS NULL)",
        );
        if (!$held) {
            return Result::databaseFailure('Could not fill the outages of the connections held unavailable: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('runtime.connection_outages holds ' . $main->changes() . ' open outages.', LogLevel::Debug)->withCategory($category);
    }
}

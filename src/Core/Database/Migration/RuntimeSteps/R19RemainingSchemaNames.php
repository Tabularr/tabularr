<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Renames `events.type` to `kind` and `connection_health` to `connection_health_states`.
 *
 * R16 runs the current {@see \App\Core\Database\Schema\RuntimeSchema} sweep, so an install
 * walking up from the floor already holds an empty `connection_health_states` beside the old
 * table. The old rows then move into it rather than being renamed over it.
 *
 * The `sqlite_stat1` rows follow the new names. `DROP INDEX` deletes an index's row and
 * `ALTER TABLE ... RENAME TO` leaves a table's rows under the old name, so without this the
 * planner treats the event kind index as unanalyzed until the weekly optimize.
 */
final class R19RemainingSchemaNames implements RuntimeMigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 19;
    }

    public function describe(): string
    {
        return 'Renaming the event kind and the connection health table';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $eventKindStatistic = $this->eventTypeIndexStatistic($main);
        if ($ddl->columnExists($main, 'events', 'type')
            && !$main->exec('ALTER TABLE "runtime"."events" RENAME COLUMN type TO kind')) {
            return Result::databaseFailure('Could not rename the event kind: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        // A database with no events table gets the index from the RuntimeSchema sweep.
        if (!$main->exec('DROP INDEX IF EXISTS runtime.idx_events_type')
            || ($ddl->columnExists($main, 'events', 'kind')
                && !$main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_events_kind ON events(kind, id)'))) {
            return Result::databaseFailure('Could not recreate the event kind index: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($eventKindStatistic !== null && !$this->writeIndexStatistic($main, 'events', 'idx_events_kind', $eventKindStatistic)) {
            return Result::databaseFailure('Could not carry the event kind index statistics: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if (!$ddl->columnExists($main, 'connection_health', 'connection_config_key')) {
            return Result::success('Runtime names renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$ddl->columnExists($main, 'connection_health_states', 'connection_config_key')) {
            if (!$main->exec('ALTER TABLE "runtime"."connection_health" RENAME TO connection_health_states')) {
                return Result::databaseFailure('Could not rename the connection health table: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            if ($this->hasStatistics($main) && !$main->exec("UPDATE \"runtime\".sqlite_stat1
                   SET tbl = 'connection_health_states',
                       idx = replace(idx, 'sqlite_autoindex_connection_health_', 'sqlite_autoindex_connection_health_states_')
                 WHERE tbl = 'connection_health'")) {
                return Result::databaseFailure('Could not carry the connection health statistics: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }

            return Result::success('Runtime names renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $moved = $main->exec('INSERT OR IGNORE INTO "runtime"."connection_health_states"
                (connection_config_key, fingerprint, status, consecutive_failures, last_checked_at, state_changed_at)
             SELECT connection_config_key, fingerprint, status, consecutive_failures, last_checked_at, state_changed_at
               FROM "runtime"."connection_health"');
        if (!$moved || !$main->exec('DROP TABLE "runtime"."connection_health"')) {
            return Result::databaseFailure('Could not move the connection health rows: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Runtime names renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** The `sqlite_stat1` row of the retired `idx_events_type`, or null when it has none. */
    private function eventTypeIndexStatistic(SqliteConnection $main): ?string
    {
        if (!$this->hasStatistics($main)) {
            return null;
        }
        $stat = $main->querySingle("SELECT stat FROM \"runtime\".sqlite_stat1 WHERE idx = 'idx_events_type'");

        return is_string($stat) ? $stat : null;
    }

    /** Replaces the `sqlite_stat1` row of a runtime index. */
    private function writeIndexStatistic(SqliteConnection $main, string $table, string $index, string $stat): bool
    {
        $delete = $main->prepare('DELETE FROM "runtime".sqlite_stat1 WHERE idx = :idx');
        $insert = $main->prepare('INSERT INTO "runtime".sqlite_stat1 (tbl, idx, stat) VALUES (:tbl, :idx, :stat)');
        if ($delete === false || $insert === false) {
            return false;
        }
        $delete->bindValue(':idx', $index, SQLITE3_TEXT);
        $insert->bindValue(':tbl', $table, SQLITE3_TEXT);
        $insert->bindValue(':idx', $index, SQLITE3_TEXT);
        $insert->bindValue(':stat', $stat, SQLITE3_TEXT);
        $written = $delete->execute() !== false && $insert->execute() !== false;
        $delete->close();
        $insert->close();

        return $written;
    }

    private function hasStatistics(SqliteConnection $main): bool
    {
        return $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'sqlite_stat1'") === 1;
    }
}

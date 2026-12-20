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
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * v366 to v367: moves what every stored run was given to work on, its list of files or folders, the
 * files a folder watcher's events named, and its plan, from its row of `jobs` into the table
 * `job_inputs`, so a progress update writes a small row again, see {@see CurrentSchema::JOB_INPUTS}.
 *
 * The runs move in order of their id, a few at a time, each group in one transaction that writes the
 * new rows and empties the old columns. A group holds at most {@see GROUP_RUNS} runs or
 * {@see GROUP_BYTES} bytes, so one plan of many megabytes and thousands of runs both move with little
 * memory, because SQLite copies one run at a time and PHP reads only their ids and sizes. A step that
 * is stopped partway leaves every run whole in one of the two places, and the next start moves the
 * runs that are left. The columns are dropped once no run needs them.
 *
 * A list or a plan that is not valid JSON moves as it is, and its run is marked as having one, so the
 * run says that it is damaged rather than working on its task's whole scope.
 */
final class V367RunInputs implements MigrationStep
{
    private const int GROUP_RUNS = 200;

    private const int GROUP_BYTES = 16_777_216;

    /** A stored document that says there is none. */
    private const string NONE = "('', '[]', '{}', 'null')";

    /** The runs that still have something to move. */
    private const string LEFT = "(target_paths_json IS NOT NULL OR plan_json IS NOT NULL
        OR (options_json LIKE '%\"watched_files\"%' AND json_valid(options_json) AND json_type(options_json, '$.watched_files') IS NOT NULL))";

    /** What the database said of a group that did not move, which the rollback would clear. */
    private string $error = '';

    public function targetVersion(): int
    {
        return 367;
    }

    public function describe(): string
    {
        return 'Moving the file list and the plan of each run into a table of their own';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec(CurrentSchema::JOB_INPUTS) === false) {
            return $this->failed($db);
        }
        foreach (CurrentSchema::JOB_INPUT_MARKS as $column => $definition) {
            if (!$ddl->addColumnIfMissing('jobs', $column, $definition)) {
                return $this->failed($db);
            }
        }
        // A step that was stopped between the two drops has moved every run.
        if ($ddl->columnExists('jobs', 'target_paths_json') && $ddl->columnExists('jobs', 'plan_json')) {
            $after = 0;
            do {
                $group = $this->nextGroup($db, $after);
                if ($group === null) {
                    return $this->failed($db);
                }
                if ($group !== [] && !$this->move($db, $group)) {
                    return $this->failed($db);
                }
                $after = $group === [] ? 0 : max($group);
            } while ($group !== []);
        }
        foreach (['target_paths_json', 'plan_json'] as $column) {
            /* sql-identifier: the two column names above */
            if ($ddl->columnExists('jobs', $column) && $db->exec('ALTER TABLE jobs DROP COLUMN ' . $column) === false) {
                return $this->failed($db);
            }
        }

        return Result::success('The file lists and the plans of the runs are in a table of their own.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of the next runs to move, which is empty when none is left, and null when the read failed.
     *
     * @return list<int>|null
     */
    private function nextGroup(SqliteConnection $db, int $after): ?array
    {
        $rows = $db->querySingle('SELECT json_group_array(json_array(id, bytes)) FROM (
            SELECT id, COALESCE(octet_length(target_paths_json), 0) + COALESCE(octet_length(plan_json), 0) + octet_length(options_json) AS bytes
              FROM jobs WHERE id > ' . $after . ' AND ' . self::LEFT . ' ORDER BY id LIMIT ' . self::GROUP_RUNS . ')');
        if (!is_string($rows)) {
            return null;
        }
        $ids = [];
        $bytes = 0;
        foreach (Json::decodeArrayOrEmpty($rows) as $row) {
            $bytes += is_array($row) ? Cast::toInt($row[1] ?? 0) : 0;
            if ($ids !== [] && $bytes > self::GROUP_BYTES) {
                break;
            }
            $ids[] = is_array($row) ? Cast::toInt($row[0] ?? 0) : 0;
        }

        return $ids;
    }

    /**
     * Moves one group of runs in one transaction.
     *
     * @param non-empty-list<int> $ids
     */
    private function move(SqliteConnection $db, array $ids): bool
    {
        $in = 'id IN (' . implode(', ', $ids) . ')';
        $statements = [
            'BEGIN IMMEDIATE',
            "INSERT INTO job_inputs (job_id, target_paths_json, watched_files_json, plan_json)
             SELECT id, targets, watched, plan FROM (
                 SELECT id,
                        CASE WHEN trim(target_paths_json) NOT IN " . self::NONE . " THEN target_paths_json END AS targets,
                        CASE WHEN json_valid(options_json) AND json_type(options_json, '$.watched_files') = 'array'
                                  AND json_array_length(options_json, '$.watched_files') > 0
                             THEN json_extract(options_json, '$.watched_files') END AS watched,
                        CASE WHEN trim(plan_json) NOT IN " . self::NONE . " THEN plan_json END AS plan
                   FROM jobs WHERE {$in})
              WHERE targets IS NOT NULL OR watched IS NOT NULL OR plan IS NOT NULL",
            "UPDATE jobs SET
                 target_count = CASE WHEN target_paths_json IS NULL OR trim(target_paths_json) IN " . self::NONE . " THEN 0
                                     WHEN json_valid(target_paths_json) THEN MAX(json_array_length(target_paths_json), 1)
                                     ELSE 1 END,
                 has_plan = plan_json IS NOT NULL AND trim(plan_json) NOT IN " . self::NONE . ",
                 options_json = CASE WHEN json_valid(options_json) AND json_type(options_json, '$.watched_files') IS NOT NULL
                                     THEN json_remove(options_json, '$.watched_files') ELSE options_json END,
                 target_paths_json = NULL, plan_json = NULL
              WHERE {$in}",
            'COMMIT',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: the statements are the literals above with the integer ids the group read */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');
                $this->error = $error;

                return false;
            }
        }

        return true;
    }

    /** @return Result<never> */
    private function failed(SqliteConnection $db): Result
    {
        return Result::databaseFailure('Could not move the file lists and the plans of the runs into a table of their own: ' . ($this->error !== '' ? $this->error : $db->lastErrorMsg()))->withCategory(LogCategory::forClass(self::class));
    }
}

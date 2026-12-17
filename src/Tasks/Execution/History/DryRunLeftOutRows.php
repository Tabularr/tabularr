<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * The rows of a finished dry run that a person left out of Run for Real on the files it found, by
 * clearing their check boxes in the task monitor's list of the files the dry run would change.
 *
 * A file row is named by its place in the run's file list, `job_listed_files.seq`, and a season
 * or title row by its unit id, because a file the run lists by path has no media file id. The
 * choice is kept in the run's own `runtime.job_data_groups` row {@see GROUP_KEY}, as an object
 * whose keys are those numbers, so each check box writes in one statement and the history prune
 * takes the choice away with the run's rows. A row is checked unless it is named here.
 */
class DryRunLeftOutRows
{
    /** The run's data group that holds the choice. It has no `seq`, so no unit read takes it. */
    public const string GROUP_KEY = 'run_for_real.left_out';

    /** The object of left-out file rows, keyed by their `seq`. */
    private const string FILES = 'files';

    /** The object of left-out season and title rows, keyed by their unit id. */
    private const string UNITS = 'units';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, LoggerInterface $logger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Leaves one row out of the run for real, or puts it back. `$unit` says whether `$id` names a
     * season or title row rather than a file row.
     *
     * @return Result<int> The rows written.
     */
    public function choose(int $jobId, int $id, bool $unit, bool $leftOut): Result
    {
        if ($jobId < 1 || $id < 0) {
            return Result::invalidArgumentFailure('A row of a dry run is named by its run and its place in the run.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $path = '$.' . ($unit ? self::UNITS : self::FILES) . '."' . $id . '"';
        $empty = Json::encodeStored([self::FILES => (object) [], self::UNITS => (object) []]) ?? '{}';

        // One statement reads and writes the choice, so two check boxes changed at once both land.
        return $this->runner->execute(
            $leftOut
                ? 'INSERT INTO "runtime"."job_data_groups" (job_id, group_key, data_json, created_at)
                   VALUES (:job_id, :group_key, json_set(:empty, :path, 1), CURRENT_TIMESTAMP)
                   ON CONFLICT(job_id, group_key) DO UPDATE SET data_json = json_set(
                       CASE WHEN json_valid(job_data_groups.data_json) THEN job_data_groups.data_json ELSE :empty END, :path, 1)'
                : 'UPDATE "runtime"."job_data_groups" SET data_json = json_remove(data_json, :path)
                   WHERE job_id = :job_id AND group_key = :group_key AND json_valid(data_json)',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [self::GROUP_KEY, SQLITE3_TEXT],
                ':path' => [$path, SQLITE3_TEXT],
            ] + ($leftOut ? [':empty' => [$empty, SQLITE3_TEXT]] : []),
            'DryRunLeftOutRows::choose',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The rows the person left out, as the `seq` of each file row and the id of each season or
     * title row.
     *
     * @return Result<array{files: list<int>, units: list<int>}>
     */
    public function of(int $jobId): Result
    {
        $fetched = $this->runner->fetchAll(
            "SELECT 0 AS is_unit, e.key AS id
             FROM \"runtime\".\"job_data_groups\" g, json_each(g.data_json, '$." . self::FILES . "') e
             WHERE g.job_id = :job_id AND g.group_key = :group_key AND json_valid(g.data_json)
             UNION ALL
             SELECT 1, e.key
             FROM \"runtime\".\"job_data_groups\" g, json_each(g.data_json, '$." . self::UNITS . "') e
             WHERE g.job_id = :job_id AND g.group_key = :group_key AND json_valid(g.data_json)",
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [self::GROUP_KEY, SQLITE3_TEXT],
            ],
            'DryRunLeftOutRows::of',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $files = [];
        $units = [];
        foreach ($fetched->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? -1);
            if ($id < 0) {
                continue;
            }
            if (RowCast::int($row['is_unit'] ?? 0) === 1) {
                $units[] = $id;
            } else {
                $files[] = $id;
            }
        }

        return Result::successWithArray(['files' => $files, 'units' => $units], 'Left-out rows loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The SQL term, over the run's list aliased `l`, that holds for a row the person left out: a
     * file row by its `seq`, or any file of a season or title row by its unit. `:job_id` is bound
     * by the caller and `$groupKey` names a placeholder bound to {@see GROUP_KEY}.
     */
    public static function leftOutTerm(string $groupKey): string
    {
        return "EXISTS (SELECT 1 FROM \"runtime\".\"job_data_groups\" lo
                 WHERE lo.job_id = l.job_id AND lo.group_key = {$groupKey} AND json_valid(lo.data_json)
                   AND (json_type(lo.data_json, '$." . self::FILES . ".\"' || l.seq || '\"') IS NOT NULL
                        OR (l.unit_id IS NOT NULL AND json_type(lo.data_json, '$." . self::UNITS . ".\"' || l.unit_id || '\"') IS NOT NULL)))";
    }
}

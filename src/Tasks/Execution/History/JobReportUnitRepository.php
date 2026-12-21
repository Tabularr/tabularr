<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\ReportUnitGroup;
use App\Tasks\Batch\Results\FileReport;

/**
 * The unit rows of a run that reports by season or title, and the counts of its units on its job.
 *
 * A unit row is a `runtime.job_data_groups` row with a `seq`, keyed by the unit's title folder, or
 * its title folder and season, so a task's own group result for the unit lands on the same row.
 * `job_listed_files.unit_id` names the row each file belongs to. The run writes a row when the unit
 * starts and when it ends, and the job's `unit_counts_json` after each end, so the chips, the
 * headline and the history count units without reading the run's files. docs/TASK_OUTCOMES.md
 * "Report units" holds the rules.
 */
class JobReportUnitRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $runnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $runnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $runnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Stamps the run with the unit it reports by and writes one queued row for each unit, in the
     * order given. A unit the run listed already, as a run started again lists it, keeps its row
     * and starts over.
     *
     * A run that writes its units a few titles at a time passes the place of the first of
     * `$groups` in the run as `$firstSeq` and `$stamp` false, and stamps the run with
     * {@see stampUnits()} once it wrote the last of them.
     *
     * @param list<ReportUnitGroup> $groups
     * @return Result<array<string, int>> Each unit's row id by its key.
     */
    public function seedUnits(int $jobId, ReportUnit $unit, array $groups, int $firstSeq = 1, bool $stamp = true): Result
    {
        $ids = [];
        $failure = null;
        $seeded = $this->transactions->runImmediateOn(RuntimeDatabase::SCHEMA_ALIAS, 'job_data_groups', function () use ($jobId, $groups, $firstSeq, &$ids, &$failure): bool {
            foreach ($groups as $seq => $group) {
                $pending = (new OutcomeTally())->plus(null, count($group->paths));
                $row = $this->runner->executeReturning(
                    'INSERT INTO "runtime"."job_data_groups" (job_id, group_key, group_label, data_json, created_at, seq, state, counts_json)
                     VALUES (:job_id, :group_key, :label, \'{}\', CURRENT_TIMESTAMP, :seq, :state, :counts)
                     ON CONFLICT(job_id, group_key) DO UPDATE SET
                         group_label = excluded.group_label,
                         seq         = excluded.seq,
                         state       = excluded.state,
                         counts_json = excluded.counts_json,
                         report_json = NULL
                     RETURNING id',
                    [
                        ':job_id'    => [$jobId, SQLITE3_INTEGER],
                        ':group_key' => [$group->key, SQLITE3_TEXT],
                        ':label'     => [$group->label, SQLITE3_TEXT],
                        ':seq'       => [$seq + $firstSeq, SQLITE3_INTEGER],
                        ':state'     => [ReportUnitState::Queued->value, SQLITE3_INTEGER],
                        ':counts'    => [$pending->toJson(), SQLITE3_TEXT],
                    ],
                    'seedUnits',
                    LogCategory::forClass(self::class),
                );
                if ($row->isFailure()) {
                    $failure = $row;
                    return false;
                }
                $ids[$group->key] = RowCast::int($row->getValue()[0]['id'] ?? 0);
            }

            return true;
        }, 'seedUnits');
        if ($seeded === false) {
            return $this->failed('Could not list the run\'s units: ', $failure);
        }
        if ($stamp) {
            $stamped = $this->stampUnits($jobId, $unit, count($groups));
            if ($stamped->isFailure()) {
                return $stamped;
            }
        }

        return Result::successWithArray($ids, 'Units listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stamps the run with the unit it reports by and its count of units, all of them queued.
     *
     * @return Result<int>
     */
    public function stampUnits(int $jobId, ReportUnit $unit, int $count): Result
    {
        return $this->runner->execute(
            'UPDATE jobs SET report_unit = :unit, unit_counts_json = :counts WHERE id = :job_id',
            [
                ':unit'   => [$unit->value, SQLITE3_TEXT],
                ':counts' => [(new OutcomeTally())->plus(null, $count)->toJson(), SQLITE3_TEXT],
                ':job_id' => [$jobId, SQLITE3_INTEGER],
            ],
            'seedUnits stamp',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Names some units of a run again, for a run that learns which names its units share only
     * once it wrote them all.
     *
     * @param array<int, string> $labels Each unit's new name by its row id.
     * @return Result<int> How many units were named again.
     */
    public function relabelUnits(int $jobId, array $labels): Result
    {
        $failure = null;
        $named = $this->transactions->runImmediateOn(RuntimeDatabase::SCHEMA_ALIAS, 'job_data_groups', function () use ($jobId, $labels, &$failure): int|false {
            $named = 0;
            foreach ($labels as $unitId => $label) {
                $done = $this->runner->execute(
                    'UPDATE "runtime"."job_data_groups" SET group_label = :label WHERE id = :id AND job_id = :job_id',
                    [':label' => [$label, SQLITE3_TEXT], ':id' => [$unitId, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER]],
                    'relabelUnits',
                    LogCategory::forClass(self::class),
                );
                if ($done->isFailure()) {
                    $failure = $done;
                    return false;
                }
                $named += RowCast::int($done->getValue());
            }

            return $named;
        }, 'relabelUnits');
        if ($named === false) {
            return $this->failed('Could not name the run\'s units: ', $failure);
        }

        return Result::successWithInt(RowCast::int($named), 'Units named.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves some units of a run to other places in its order, for a run that learns the place of
     * each unit's first file only once it wrote them all.
     *
     * @param array<int, int> $places Each unit's place by its row id.
     * @return Result<int> How many units were moved.
     */
    public function placeUnits(int $jobId, array $places): Result
    {
        $failure = null;
        $placed = $this->transactions->runImmediateOn(RuntimeDatabase::SCHEMA_ALIAS, 'job_data_groups', function () use ($jobId, $places, &$failure): int|false {
            $placed = 0;
            foreach ($places as $unitId => $seq) {
                $done = $this->runner->execute(
                    'UPDATE "runtime"."job_data_groups" SET seq = :seq WHERE id = :id AND job_id = :job_id',
                    [':seq' => [$seq, SQLITE3_INTEGER], ':id' => [$unitId, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER]],
                    'placeUnits',
                    LogCategory::forClass(self::class),
                );
                if ($done->isFailure()) {
                    $failure = $done;
                    return false;
                }
                $placed += RowCast::int($done->getValue());
            }

            return $placed;
        }, 'placeUnits');
        if ($placed === false) {
            return $this->failed('Could not order the run\'s units: ', $failure);
        }

        return Result::successWithInt(RowCast::int($placed), 'Units placed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the season or title rows of a run that ended while it was still listing its files,
     * and leaves the run reporting by file with no units, as a run that listed none.
     *
     * @return Result<int> How many rows were removed.
     */
    public function dropUnits(int $jobId): Result
    {
        $removed = 0;
        do {
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."job_data_groups" WHERE id IN (SELECT id FROM "runtime"."job_data_groups" WHERE job_id = :job_id AND seq IS NOT NULL LIMIT 5000)',
                [':job_id' => [$jobId, SQLITE3_INTEGER]],
                'dropUnits',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $removed += $deleted->getValue();
        } while ($deleted->getValue() > 0);
        $reset = $this->runner->execute(
            "UPDATE jobs SET report_unit = 'file', unit_counts_json = NULL WHERE id = :job_id",
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'dropUnits reset',
            LogCategory::forClass(self::class),
        );
        if ($reset->isFailure()) {
            return $reset;
        }

        return Result::successWithInt($removed, 'Units removed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the units of a run that no file row of the run names, which the listing of a run
     * that ended while it was still listing its files wrote for the rows it then lost, a few
     * thousand at a time, and leaves the units whose files the run keeps.
     *
     * @return Result<int> How many units were removed.
     */
    public function dropUnitsWithoutFiles(int $jobId): Result
    {
        $removed = 0;
        do {
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."job_data_groups" WHERE id IN (SELECT g.id FROM "runtime"."job_data_groups" g WHERE g.job_id = :job_id AND g.seq IS NOT NULL
                     AND g.id NOT IN (SELECT l.unit_id FROM "runtime"."job_listed_files" l WHERE l.job_id = :job_id AND l.unit_id IS NOT NULL) LIMIT 5000)',
                [':job_id' => [$jobId, SQLITE3_INTEGER]],
                'dropUnitsWithoutFiles',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $removed += $deleted->getValue();
        } while ($deleted->getValue() > 0);

        return Result::successWithInt($removed, 'Units without files removed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Names the unit of each listed file of the run, found by the path the run listed it under.
     * A file with a media_files row is found by that row's path, and one listed by path by its
     * `job_files` row.
     *
     * @param array<string, int> $unitIdByPath
     * @return Result<int> How many files took their unit.
     */
    public function assignFiles(int $jobId, array $unitIdByPath): Result
    {
        if ($unitIdByPath === []) {
            return Result::successWithInt(0, 'No files to assign.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $failure = null;
        $assigned = $this->transactions->runImmediateOn(RuntimeDatabase::SCHEMA_ALIAS, 'job_files', function () use ($jobId, $unitIdByPath, &$failure): int|false {
            foreach ([
                'DROP TABLE IF EXISTS temp.report_unit_paths',
                'CREATE TEMP TABLE report_unit_paths (path TEXT PRIMARY KEY, unit_id INTEGER NOT NULL) WITHOUT ROWID',
            ] as $sql) {
                $made = $this->runner->execute($sql, [], 'assignFiles temp', LogCategory::forClass(self::class));
                if ($made->isFailure()) {
                    $failure = $made;
                    return false;
                }
            }
            foreach ($unitIdByPath as $path => $unitId) {
                $put = $this->runner->execute(
                    'INSERT OR REPLACE INTO temp.report_unit_paths (path, unit_id) VALUES (:path, :unit_id)',
                    [':path' => [(string) $path, SQLITE3_TEXT], ':unit_id' => [$unitId, SQLITE3_INTEGER]],
                    'assignFiles path',
                    LogCategory::forClass(self::class),
                );
                if ($put->isFailure()) {
                    $failure = $put;
                    return false;
                }
            }
            $updated = $this->runner->execute(
                'UPDATE "runtime"."job_listed_files"
                 SET unit_id = (
                     SELECT p.unit_id FROM temp.report_unit_paths p
                     WHERE p.path = CASE WHEN job_listed_files.media_file_id > 0
                         THEN (SELECT mf.file_path FROM media_files mf WHERE mf.id = job_listed_files.media_file_id)
                         ELSE (SELECT jf.file_path FROM "runtime"."job_files" jf WHERE jf.id = job_listed_files.job_file_id) END
                 )
                 WHERE job_id = :job_id',
                [':job_id' => [$jobId, SQLITE3_INTEGER]],
                'assignFiles update',
                LogCategory::forClass(self::class),
            );
            $dropped = $this->runner->execute('DROP TABLE IF EXISTS temp.report_unit_paths', [], 'assignFiles drop', LogCategory::forClass(self::class));
            if ($updated->isFailure() || $dropped->isFailure()) {
                $failure = $updated->isFailure() ? $updated : $dropped;
                return false;
            }

            return $updated->getValue();
        }, 'assignFiles');
        if (!is_int($assigned)) {
            return $this->failed('Could not name the unit of each of the run\'s files: ', $failure);
        }

        return Result::successWithInt($assigned, 'Files assigned to their units.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes one unit's state and the mix of its files, with the task's report for the whole
     * unit when it gave one.
     *
     * @return Result<null>
     */
    public function writeUnit(int $jobId, int $unitId, ReportUnitState $state, OutcomeTally $files, ?string $reportJson = null): Result
    {
        $result = $this->runner->execute(
            'UPDATE "runtime"."job_data_groups"
             SET state = :state, counts_json = :counts, report_json = COALESCE(:report, report_json)
             WHERE id = :id AND job_id = :job_id',
            [
                ':state'  => [$state->value, SQLITE3_INTEGER],
                ':counts' => [$files->toJson(), SQLITE3_TEXT],
                ':report' => [$reportJson, $reportJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':id'     => [$unitId, SQLITE3_INTEGER],
                ':job_id' => [$jobId, SQLITE3_INTEGER],
            ],
            'writeUnit',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::success('Unit written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Counts the run's units by state and stores the counts on its job.
     *
     * @return Result<OutcomeTally>
     */
    public function refreshJobCounts(int $jobId): Result
    {
        $tally = $this->unitTally($jobId);
        if ($tally->isFailure()) {
            return $tally;
        }
        $written = $this->runner->execute(
            'UPDATE jobs SET unit_counts_json = :counts WHERE id = :job_id AND report_unit <> :file',
            [
                ':counts' => [$tally->getValue()->toJson(), SQLITE3_TEXT],
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':file'   => [ReportUnit::File->value, SQLITE3_TEXT],
            ],
            'refreshJobCounts',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return $tally;
    }

    /**
     * Gives every unit a finished run left queued or in flight the state of its files, which the
     * sweep of the files the run never reached has already settled, and counts the run's units
     * again. A unit the run never reached, because every file of it went unreached or it lists none,
     * reads as its files do, "Not reached before the run was canceled", which
     * {@see notReachedCount()} counts. A run that lists no unit changes nothing.
     *
     * @return Result<int> How many units were settled.
     */
    public function settleUnfinished(int $jobId): Result
    {
        $open = $this->runner->fetchAll(
            'SELECT l.unit_id, l.state, COUNT(1) AS total, SUM(r.summary = :reason) AS unreached, SUM(r.summary = :working) AS working
             FROM "runtime"."job_data_groups" g
             JOIN "runtime"."job_listed_files" l ON l.job_id = g.job_id AND l.unit_id = g.id
             LEFT JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
             WHERE g.job_id = :job_id AND g.seq IS NOT NULL AND g.state IN (:queued, :processing)
             GROUP BY l.unit_id, l.state',
            [
                ':job_id'     => [$jobId, SQLITE3_INTEGER],
                ':reason'     => [JobListedFileRepository::CANCELED_REASON, SQLITE3_TEXT],
                ':working'    => [JobListedFileRepository::CANCELED_WHILE_WORKING_REASON, SQLITE3_TEXT],
                ':queued'     => [ReportUnitState::Queued->value, SQLITE3_INTEGER],
                ':processing' => [ReportUnitState::Processing->value, SQLITE3_INTEGER],
            ],
            'settleUnfinished read',
            LogCategory::forClass(self::class),
        );
        if ($open->isFailure()) {
            return $open;
        }
        $tallies = [];
        $unreached = [];
        $working = [];
        foreach ($open->getValue() as $row) {
            $unitId = RowCast::int($row['unit_id']);
            $tab = JobFileState::tryFrom(RowCast::int($row['state']))?->tab() ?? TaskMonitorTab::Skipped;
            $tallies[$unitId] = ($tallies[$unitId] ?? new OutcomeTally())->plus($tab, RowCast::int($row['total']));
            $unreached[$unitId] = ($unreached[$unitId] ?? 0) + RowCast::int($row['unreached'] ?? 0);
            $working[$unitId] = ($working[$unitId] ?? 0) + RowCast::int($row['working'] ?? 0);
        }
        $notReached = self::notReachedReport();
        foreach ($tallies as $unitId => $tally) {
            // A unit whose files the run left unfinished, one of them in work, says the run was
            // canceled while it worked on it, because "not reached" would be untrue of it.
            $report = match (true) {
                $unreached[$unitId] + $working[$unitId] < $tally->total() => null,
                $working[$unitId] > 0 => self::canceledWhileWorkingReport(),
                default => $notReached,
            };
            $written = $this->writeUnit($jobId, $unitId, ReportUnitState::worstOf($tally), $tally, $report);
            if ($written->isFailure()) {
                return $written;
            }
        }
        // A unit none of whose files the run listed has nothing to read, and the run never reached it.
        $empty = $this->runner->execute(
            'UPDATE "runtime"."job_data_groups" SET state = :skipped, report_json = COALESCE(report_json, :report)
             WHERE job_id = :job_id AND seq IS NOT NULL AND state IN (:queued, :processing)',
            [
                ':skipped'    => [ReportUnitState::Skipped->value, SQLITE3_INTEGER],
                ':report'     => [$notReached, SQLITE3_TEXT],
                ':job_id'     => [$jobId, SQLITE3_INTEGER],
                ':queued'     => [ReportUnitState::Queued->value, SQLITE3_INTEGER],
                ':processing' => [ReportUnitState::Processing->value, SQLITE3_INTEGER],
            ],
            'settleUnfinished empty',
            LogCategory::forClass(self::class),
        );
        if ($empty->isFailure()) {
            return $empty;
        }
        $counts = $this->refreshJobCounts($jobId);
        if ($counts->isFailure()) {
            return $counts;
        }

        return Result::successWithInt(count($tallies) + $empty->getValue(), 'Unfinished units settled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many units a stopped run never reached, which the progress band leaves out of the units it
     * counts as done and names on their own.
     *
     * @return Result<int>
     */
    public function notReachedCount(int $jobId): Result
    {
        return $this->skippedUnitsWith($jobId, self::notReachedReport(), 'notReachedCount');
    }

    /**
     * How many units a canceled run was working on when it was canceled, which the progress band
     * leaves out of the units it counts as done and names on their own, apart from those it never
     * reached. A run canceled before this report existed has none.
     *
     * @return Result<int>
     */
    public function canceledWhileWorkingCount(int $jobId): Result
    {
        return $this->skippedUnitsWith($jobId, self::canceledWhileWorkingReport(), 'canceledWhileWorkingCount');
    }

    /** @return Result<int> */
    private function skippedUnitsWith(int $jobId, string $report, string $label): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(1) FROM "runtime"."job_data_groups"
             WHERE job_id = :job_id AND state = :skipped AND seq IS NOT NULL AND report_json = :report',
            [
                ':job_id'  => [$jobId, SQLITE3_INTEGER],
                ':skipped' => [ReportUnitState::Skipped->value, SQLITE3_INTEGER],
                ':report'  => [$report, SQLITE3_TEXT],
            ],
            $label,
            LogCategory::forClass(self::class),
        );
    }

    /** The stored report of a unit the run never reached, which reads as its files do. */
    private static function notReachedReport(): string
    {
        return FileReport::summary(JobListedFileRepository::CANCELED_REASON)->toJson();
    }

    /** The stored report of a unit a canceled run was working on, which reads as its file in work does. */
    private static function canceledWhileWorkingReport(): string
    {
        return FileReport::summary(JobListedFileRepository::CANCELED_WHILE_WORKING_REASON)->toJson();
    }

    /**
     * The count of the run's units behind each task monitor tab, every tab present.
     *
     * @return Result<array<string, int>>
     */
    public function tabCounts(int $jobId): Result
    {
        $tally = $this->unitTally($jobId);
        if ($tally->isFailure()) {
            return $tally;
        }

        return Result::successWithArray($tally->getValue()->tabCounts(), 'Unit tab counts loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of the run's units in the run's order, filtered to one tab and an optional search
     * that finds a unit by its own name or by the name of one of its files.
     *
     * @return Result<array{rows: list<array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}>
     */
    public function unitPage(int $jobId, int $page, int $pageSize, string $query = '', TaskMonitorTab $tab = TaskMonitorTab::All): Result
    {
        $page = max(1, $page);
        $pageSize = max(1, min(1000, $pageSize));
        $params = [':job_id' => [$jobId, SQLITE3_INTEGER]];
        $where = ['g.job_id = :job_id', 'g.seq IS NOT NULL'];
        if ($tab !== TaskMonitorTab::All) {
            $where[] = 'g.state = :state';
            $params[':state'] = [ReportUnitState::ofTab($tab)->value, SQLITE3_INTEGER];
        }
        $query = trim($query);
        if ($query !== '') {
            $params[':search'] = ['%' . $query . '%', SQLITE3_TEXT];
            $where[] = "(UNICODE_LOWER(COALESCE(g.group_label, '')) LIKE UNICODE_LOWER(:search)
                OR EXISTS (
                    SELECT 1 FROM \"runtime\".\"job_listed_files\" sl INDEXED BY idx_job_listed_files_unit
                    LEFT JOIN media_files smf ON smf.id = sl.media_file_id
                    LEFT JOIN \"runtime\".\"job_files\" sjf ON sjf.id = sl.job_file_id
                    WHERE sl.job_id = g.job_id AND sl.unit_id = g.id
                      AND UNICODE_LOWER(COALESCE(smf.filename, sjf.file_path, '')) LIKE UNICODE_LOWER(:search)
                ))";
        }
        $whereSql = implode(' AND ', $where);

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $count = $this->runner->fetchScalarInt(
            'SELECT COUNT(1) FROM "runtime"."job_data_groups" g WHERE ' . $whereSql,
            $params,
            'unitPage count',
            LogCategory::forClass(self::class),
        );
        if ($count->isFailure()) {
            return $count;
        }
        $total = $count->getValue();
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = min($page, $totalPages);

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $rows = $this->runner->fetchAll(
            'SELECT g.id, g.group_key, g.group_label, g.state, g.counts_json, g.report_json, g.data_json, g.seq,
                    (SELECT l.media_file_id FROM "runtime"."job_listed_files" l INDEXED BY idx_job_listed_files_unit
                      WHERE l.job_id = g.job_id AND l.unit_id = g.id AND l.media_file_id > 0 ORDER BY l.seq LIMIT 1) AS first_media_file_id
             FROM "runtime"."job_data_groups" g
             WHERE ' . $whereSql . '
             ORDER BY g.seq
             LIMIT :limit OFFSET :offset',
            $params + [':limit' => [$pageSize, SQLITE3_INTEGER], ':offset' => [($page - 1) * $pageSize, SQLITE3_INTEGER]],
            'unitPage rows',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray([
            'rows'        => array_values($rows->getValue()),
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
        ], 'Paged units loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One unit row of the run, or an empty array when the run has no such unit.
     *
     * @return Result<array<string, mixed>>
     */
    public function unitRow(int $jobId, int $unitId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT g.id, g.group_key, g.group_label, g.state, g.counts_json, g.report_json, g.data_json, g.seq,
                    (SELECT l.media_file_id FROM "runtime"."job_listed_files" l INDEXED BY idx_job_listed_files_unit
                      WHERE l.job_id = g.job_id AND l.unit_id = g.id AND l.media_file_id > 0 ORDER BY l.seq LIMIT 1) AS first_media_file_id
             FROM "runtime"."job_data_groups" g
             WHERE g.id = :id AND g.job_id = :job_id AND g.seq IS NOT NULL',
            [':id' => [$unitId, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER]],
            'unitRow',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithArray($row->getValue() ?? [], 'Unit loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The season of each file the library database places in one, by its path, for the files of a
     * season run that sit in no season folder. A file the database has no season for is left out.
     *
     * @param list<string> $paths
     * @return Result<array<string, int>>
     */
    public function seasonNumbersOf(array $paths): Result
    {
        $seasons = [];
        foreach (array_chunk(array_values(array_unique($paths)), 500) as $chunk) {
            $in = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_TEXT);
            /* sql-identifier: a run of bound placeholders */
            $rows = $this->runner->fetchAll(
                'SELECT mf.file_path, MIN(v.number) AS season
                 FROM media_files mf
                 JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
                 JOIN media_entries e ON e.id = mei.media_entry_id
                 JOIN media_volumes v ON v.id = e.media_volume_id
                 WHERE mf.file_path IN (' . $in->sql . ') AND mf.deleted_at IS NULL AND v.number IS NOT NULL
                 GROUP BY mf.file_path',
                $in->bindings,
                'seasonNumbersOf',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $seasons[RowCast::string($row['file_path'])] = RowCast::int($row['season']);
            }
        }

        return Result::successWithArray($seasons, 'Seasons read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run's units counted by state.
     *
     * @return Result<OutcomeTally>
     */
    private function unitTally(int $jobId): Result
    {
        // A unit's state is the worst of its files', so a unit whose own tally counts a changed
        // file and whose state is another counts apart, as a unit that also changed.
        $rows = $this->runner->fetchAll(
            'SELECT state, COUNT(1) AS total,
                    SUM(CASE WHEN json_valid(counts_json) AND json_extract(counts_json, :changed_path) > 0 THEN 1 ELSE 0 END) AS with_changes
               FROM "runtime"."job_data_groups"
             WHERE job_id = :job_id AND seq IS NOT NULL GROUP BY state',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':changed_path' => ['$.' . TaskMonitorTab::Changed->value, SQLITE3_TEXT]],
            'unitTally',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $tally = new OutcomeTally();
        foreach ($rows->getValue() as $row) {
            $state = ReportUnitState::tryFrom(RowCast::int($row['state'])) ?? ReportUnitState::Queued;
            $tally = $tally->plus($state->tab(), RowCast::int($row['total']));
            if (OutcomeTally::setsChangesAside($state->tab())) {
                $tally = $tally->plusAlsoChanged(RowCast::int($row['with_changes'] ?? 0));
            }
        }

        return Result::successWithObject($tally, 'Units counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A failed write named by what it was doing.
     *
     * @param Result<mixed>|null $failure
     * @return Result<never>
     */
    private function failed(string $what, ?Result $failure): Result
    {
        $result = Result::databaseFailure($what . ($failure?->getMessage() ?? $this->db->lastErrorMsg()))->withCategory(LogCategory::forClass(self::class));
        $this->logger->debug($result->getMessage(), LogCategory::forClass(self::class));

        return $result;
    }
}

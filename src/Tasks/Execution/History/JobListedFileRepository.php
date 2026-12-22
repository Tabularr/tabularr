<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Writes the narrow list of every file in a run, the run's reasons, and the `job_files` row a
 * file keeps when it has something to say.
 *
 * A list row is the file's place and state in the run. A `job_files` row holds what a list row
 * cannot: a change, a failure, details, a log, a ledger, Finder data, a produced file or a
 * path with no media_files row. docs/TASK_FILE_REPORTS.md "The run's file list" hold the rules.
 * Every write runs in a runtime.db write transaction, its own or one the caller holds.
 */
class JobListedFileRepository
{
    /** The reason a canceled run gives a file it never reached, docs/TASK_FILE_REPORTS.md "The run's file list". */
    public const string CANCELED_REASON = 'Not reached before the run was canceled';

    /**
     * The reason a canceled run gives the file it was working on, a season or a title included,
     * because "not reached" would be untrue of it. It names no noun, so it reads on every row.
     */
    public const string CANCELED_WHILE_WORKING_REASON = 'Canceled while the run was working on it';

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
     * Appends files to a run's list in the order given, which is the order the monitor shows.
     *
     * A file already listed keeps its place. A path with no media_files row gets a `job_files`
     * row holding the path, and a path listed already is skipped. A file with a `unitId` is listed
     * in that season or title row, as a run that writes its list after its units names it.
     *
     * @param list<array{mediaFileId: int, path: string, unitId?: int}> $files
     * @return Result<int> How many files were added.
     */
    public function seed(int $jobId, array $files): Result
    {
        if ($jobId < 1 || $files === []) {
            return Result::successWithInt(0, 'No files to list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        $added = $this->inTransaction(function () use ($jobId, $files, &$failure): int|false {
            $last = $this->lastSeq($jobId);
            if ($last->isFailure()) {
                $failure = $last;
                return false;
            }
            $seq = $last->getValue();
            $added = 0;
            foreach ($files as $file) {
                $unitId = ($file['unitId'] ?? 0) > 0 ? $file['unitId'] : null;
                $inserted = $file['mediaFileId'] > 0
                    ? $this->insertListRow($jobId, $seq + 1, $file['mediaFileId'], null, $unitId)
                    : $this->insertPathRow($jobId, $seq + 1, $file['path'], $unitId);
                if ($inserted->isFailure()) {
                    $failure = $inserted;
                    return false;
                }
                if ($inserted->getValue() > 0) {
                    $seq++;
                    $added++;
                }
            }

            return $added;
        }, 'seed');

        if ($added === false) {
            return $this->failed('Could not list the run\'s files: ', $failure);
        }

        return Result::successWithInt($added, 'Files listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Appends the files a run's working table lists after place `$afterSeq` up to place
     * `$lastSeq` to the run's list, in the working table's order, as {@see seed()} appends files
     * given to it: a file the run lists already keeps its place, a path with no library ID gets a
     * `job_files` row that holds it, and each file is listed in its season or title row. The
     * working table is the temporary `run_list`, `run_ids`, and `run_unit_of` of this connection,
     * which {@see \App\Tasks\Batch\Models\ListedFilesTable} describes, so the files are written in
     * SQL, a few thousand to a statement, and none passes through PHP.
     *
     * @return Result<int> How many files were added.
     */
    public function seedFromWorkingTable(int $jobId, int $afterSeq, int $lastSeq): Result
    {
        if ($jobId < 1 || $lastSeq <= $afterSeq) {
            return Result::successWithInt(0, 'No files to list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        $added = $this->inTransaction(function () use ($jobId, $afterSeq, $lastSeq, &$failure): int|false {
            $last = $this->lastSeq($jobId);
            if ($last->isFailure()) {
                $failure = $last;
                return false;
            }
            $range = [':job_id' => [$jobId, SQLITE3_INTEGER], ':after' => [$afterSeq, SQLITE3_INTEGER], ':last' => [$lastSeq, SQLITE3_INTEGER]];
            foreach ([
                ['CREATE TEMP TABLE IF NOT EXISTS run_seed (seq INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, path TEXT, unit_id INTEGER)', []],
                ['DELETE FROM temp.run_seed', []],
                // The files of the range the run does not list yet, each by its library ID or, with
                // none, by its path, as seed() skips a file whose row is there already.
                ['INSERT INTO temp.run_seed (seq, media_file_id, path, unit_id)
                  SELECT l.seq, coalesce(i.media_file_id, 0), CASE WHEN i.media_file_id IS NULL THEN l.path END, nullif(u.unit_id, 0)
                  FROM temp.run_list l
                  LEFT JOIN temp.run_ids i ON i.seq = l.seq
                  LEFT JOIN temp.run_unit_of u ON u.seq = l.seq
                  WHERE l.seq > :after AND l.seq <= :last
                    AND CASE WHEN i.media_file_id IS NOT NULL
                        THEN NOT EXISTS (SELECT 1 FROM "runtime"."job_listed_files" x WHERE x.media_file_id = i.media_file_id AND x.job_id = :job_id AND x.media_file_id > 0)
                        ELSE NOT EXISTS (SELECT 1 FROM "runtime"."job_files" f WHERE f.job_id = :job_id AND f.media_file_id = 0 AND f.file_path = l.path)
                    END', $range],
                // The literal `media_file_id = 0` keeps the conflict on idx_job_files_job_path.
                ["INSERT OR IGNORE INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status, created_at)
                  SELECT :job_id, 0, s.path, 'queued', :now FROM temp.run_seed s WHERE s.media_file_id = 0 ORDER BY s.seq",
                    [':job_id' => [$jobId, SQLITE3_INTEGER], ':now' => [DbClock::now(), SQLITE3_TEXT]]],
            ] as [$sql, $bindings]) {
                /* sql-identifier: each statement is a literal of this method */
                $done = $this->runner->execute($sql, $bindings, 'seedFromWorkingTable', LogCategory::forClass(self::class));
                if ($done->isFailure()) {
                    $failure = $done;
                    return false;
                }
            }
            $listed = $this->runner->execute(
                'INSERT OR IGNORE INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, job_file_id, unit_id)
                 SELECT :job_id, :base + row_number() OVER (ORDER BY s.seq), s.media_file_id, f.id, s.unit_id
                 FROM temp.run_seed s
                 LEFT JOIN "runtime"."job_files" f ON s.media_file_id = 0 AND f.job_id = :job_id AND f.media_file_id = 0 AND f.file_path = s.path
                 ORDER BY s.seq',
                [':job_id' => [$jobId, SQLITE3_INTEGER], ':base' => [$last->getValue(), SQLITE3_INTEGER]],
                'seedFromWorkingTable list',
                LogCategory::forClass(self::class),
            );
            if ($listed->isFailure()) {
                $failure = $listed;
                return false;
            }

            return $listed->getValue();
        }, 'seedFromWorkingTable');

        if ($added === false) {
            return $this->failed('Could not list the run\'s files: ', $failure);
        }

        return Result::successWithInt($added, 'Files listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the file rows a run listed but never worked on, and the `job_files` rows that hold
     * only their paths, for a run that ended while it was still listing its files. A row that
     * holds a result stays, because a run that waited and looks again, as Ask Connections to
     * Rescan does when a server is busy, lists its files again under the rows its first look
     * worked on. It removes them a few thousand at a time, so another run's writes wait for none
     * of it long.
     *
     * @return Result<int> How many file rows were removed.
     */
    public function dropList(int $jobId): Result
    {
        $removed = 0;
        foreach ([
            'DELETE FROM "runtime"."job_listed_files" WHERE job_id = :job_id AND seq IN (SELECT seq FROM "runtime"."job_listed_files" WHERE job_id = :job_id AND state = 0 LIMIT 5000)',
            'DELETE FROM "runtime"."job_files" WHERE id IN (SELECT f.id FROM "runtime"."job_files" f WHERE f.job_id = :job_id AND f.status = \'queued\'
                 AND NOT EXISTS (SELECT 1 FROM "runtime"."job_listed_files" l WHERE l.job_id = :job_id AND l.job_file_id = f.id) LIMIT 5000)',
        ] as $index => $sql) {
            do {
                $deleted = $this->runner->execute($sql, [':job_id' => [$jobId, SQLITE3_INTEGER]], 'dropList', LogCategory::forClass(self::class));
                if ($deleted->isFailure()) {
                    return $this->failed('Could not remove the file rows of a run that ended while it was finding files: ', $deleted);
                }
                $removed += $index === 0 ? $deleted->getValue() : 0;
            } while ($deleted->getValue() > 0);
        }

        return Result::successWithInt($removed, 'File rows removed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records one file's result in its own transaction.
     *
     * @return Result<int> The file's `job_files` row id, or 0 when it keeps none.
     */
    public function resolve(int $jobId, JobFileResult $result): Result
    {
        $all = $this->resolveAll($jobId, [$result]);
        if ($all->isFailure()) {
            return $all;
        }

        return Result::successWithInt($all->getValue()[0] ?? 0, 'File result recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records several files' results in one transaction, which interns each reason once.
     *
     * @param list<JobFileResult> $results
     * @return Result<array<int, int>> Each result's `job_files` row id, or 0, keyed as given.
     */
    public function resolveAll(int $jobId, array $results): Result
    {
        if ($jobId < 1 || $results === []) {
            return Result::successWithArray([], 'No file results to record.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        $ids = $this->inTransaction(function () use ($jobId, $results, &$failure): array|false {
            $reasons = [];
            $ids = [];
            foreach ($results as $i => $result) {
                $written = $this->writeResolution($jobId, $result, $reasons);
                if ($written->isFailure()) {
                    $failure = $written;
                    return false;
                }
                $ids[$i] = $written->getValue();
            }

            return $ids;
        }, 'resolveAll');

        if ($ids === false) {
            return $this->failed('Could not record the file results: ', $failure);
        }

        return Result::successWithArray($ids, 'File results recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records one file's result inside a write transaction the caller holds on runtime.db.
     *
     * The state and reason go on the list row, which is added at the end of the run when
     * discovery never listed the file. A `job_files` row is written when the result needs one
     * or the file has one already. A result that names its file by path takes the row the run
     * lists that file's id on.
     *
     * @param array<string, int> $reasons The run's reasons interned so far in this transaction, by sentence.
     * @return Result<int> The file's `job_files` row id, or 0 when it keeps none.
     */
    public function writeResolution(int $jobId, JobFileResult $result, array &$reasons): Result
    {
        $listed = $this->listedRow($jobId, $result->mediaFileId, $result->path);
        if ($listed->isFailure()) {
            return $listed;
        }
        $row = $listed->getValue();
        if ($row['seq'] < 1 && $result->mediaFileId < 1) {
            $known = $this->listedIdOfPath($jobId, $result->path);
            if ($known->isFailure()) {
                return $known;
            }
            if ($known->getValue() > 0) {
                return $this->writeResolution($jobId, $result->forMediaFile($known->getValue()), $reasons);
            }
        }
        $detailId = $row['jobFileId'];

        $state = $result->state();
        $reason = $result->reason();
        $reasonId = null;
        if ($reason !== null) {
            $interned = $this->reasonId($jobId, $reason, $reasons);
            if ($interned->isFailure()) {
                return $interned;
            }
            $reasonId = $interned->getValue();
        }

        if ($detailId > 0 || $result->needsDetail()) {
            $detail = $this->writeDetail($jobId, $detailId, $result, $reason === null ? $result->reportJson : null);
            if ($detail->isFailure()) {
                return $detail;
            }
            $detailId = $detail->getValue();
        }

        $written = $row['seq'] > 0
            ? $this->runner->execute(
                'UPDATE "runtime"."job_listed_files" SET state = :state, reason_id = :reason_id, job_file_id = :job_file_id
                 WHERE job_id = :job_id AND seq = :seq',
                [
                    ':state'       => [$state->value, SQLITE3_INTEGER],
                    ':reason_id'   => [$reasonId, $reasonId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                    ':job_file_id' => [$detailId > 0 ? $detailId : null, $detailId > 0 ? SQLITE3_INTEGER : SQLITE3_NULL],
                    ':job_id'      => [$jobId, SQLITE3_INTEGER],
                    ':seq'         => [$row['seq'], SQLITE3_INTEGER],
                ],
                'writeResolution',
                LogCategory::forClass(self::class),
            )
            : $this->appendResolved($jobId, $result->mediaFileId, $state, $reasonId, $detailId);
        if ($written->isFailure()) {
            return $written;
        }

        return Result::successWithInt($detailId, 'File result written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The `job_files` row of a listed file, written first when the file has none, so Finder
     * data, a produced file or a log has a row to land on.
     *
     * @return Result<int> The row id, or 0 when the run does not list the file.
     */
    public function detailRowId(int $jobId, int $mediaFileId): Result
    {
        if ($jobId < 1 || $mediaFileId < 1) {
            return Result::successWithInt(0, 'No listed file to keep detail for.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        $id = $this->inTransaction(function () use ($jobId, $mediaFileId, &$failure): int|false {
            $listed = $this->listedRow($jobId, $mediaFileId, '');
            if ($listed->isFailure()) {
                $failure = $listed;
                return false;
            }
            $row = $listed->getValue();
            if ($row['jobFileId'] > 0 || $row['seq'] < 1) {
                return $row['jobFileId'];
            }

            $inserted = $this->runner->execute(
                'INSERT INTO "runtime"."job_files" (job_id, media_file_id, status, created_at)
                 VALUES (:job_id, :media_file_id, :status, :now)',
                [
                    ':job_id'        => [$jobId, SQLITE3_INTEGER],
                    ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER],
                    ':status'        => [JobFileState::from($row['state'])->statusWord(), SQLITE3_TEXT],
                    ':now'           => [DbClock::now(), SQLITE3_TEXT],
                ],
                'detailRowId insert',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                $failure = $inserted;
                return false;
            }
            $id = (int) $this->db->lastInsertRowID();
            $linked = $this->runner->execute(
                'UPDATE "runtime"."job_listed_files" SET job_file_id = :job_file_id WHERE job_id = :job_id AND seq = :seq',
                [':job_file_id' => [$id, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER], ':seq' => [$row['seq'], SQLITE3_INTEGER]],
                'detailRowId link',
                LogCategory::forClass(self::class),
            );
            if ($linked->isFailure()) {
                $failure = $linked;
                return false;
            }

            return $id;
        }, 'detailRowId');

        if ($id === false) {
            return $this->failed('Could not keep a file\'s detail: ', $failure);
        }

        return Result::successWithInt($id, 'Detail row ready.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks every file a finished run never reached as skipped, with `$reason` when one is
     * given. When `$workingReason` is given too, the file the run was working on, which is
     * `$inFlightMediaFileId` or a file it held a claim on, takes that reason instead. A file's
     * `job_files` row, when it has one, says skipped too. A row that only a claim listed, such as
     * the title folder a run held when it was canceled, leaves the list, because the run was never
     * given that file.
     *
     * @return Result<int> How many files were swept.
     */
    public function resolveUnreached(int $jobId, ?string $reason, ?string $workingReason = null, int $inFlightMediaFileId = 0): Result
    {
        $failure = null;
        $swept = $this->inTransaction(function () use ($jobId, $reason, $workingReason, $inFlightMediaFileId, &$failure): int|false {
            $ids = ['reason' => null, 'working' => null];
            $reasons = [];
            foreach (['reason' => $reason, 'working' => $workingReason] as $which => $summary) {
                if ($summary === null) {
                    continue;
                }
                $interned = $this->reasonId($jobId, $summary, $reasons);
                if ($interned->isFailure()) {
                    $failure = $interned;
                    return false;
                }
                $ids[$which] = $interned->getValue();
            }
            ['reason' => $reasonId, 'working' => $workingId] = $ids;

            // Each statement reads only this run's rows: the list rows on the path index, which
            // holds the rows of a run's files listed by path, and the job_files rows on the index of
            // the run, because no index of job_files seeks both the run and a media_file_id of 0
            // and the index of media_file_id alone would read the path rows of every run.
            foreach ([
                '/* plan-audit-allow */ DELETE FROM "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path
                 WHERE job_id = :job_id AND media_file_id = 0 AND state = 1 AND job_file_id IN (
                     SELECT id FROM "runtime"."job_files" INDEXED BY idx_job_files_job WHERE job_id = :job_id AND media_file_id = 0 AND status = :claimed
                 )',
                '/* plan-audit-allow */ DELETE FROM "runtime"."job_files" INDEXED BY idx_job_files_job WHERE job_id = :job_id AND media_file_id = 0 AND status = :claimed',
            ] as $sql) {
                $claimed = $this->runner->execute($sql, [
                    ':job_id'  => [$jobId, SQLITE3_INTEGER],
                    ':claimed' => [JobFileState::Processing->statusWord(), SQLITE3_TEXT],
                ], 'resolveUnreached claimed', LogCategory::forClass(self::class));
                if ($claimed->isFailure()) {
                    $failure = $claimed;
                    return false;
                }
            }

            $details = $this->runner->execute(
                "UPDATE \"runtime\".\"job_files\" SET status = 'skipped', resolved_at = :now
                 WHERE id IN (
                     SELECT job_file_id FROM \"runtime\".\"job_listed_files\"
                     WHERE job_id = :job_id AND state IN (0, 1) AND job_file_id IS NOT NULL
                 )",
                [':job_id' => [$jobId, SQLITE3_INTEGER], ':now' => [DbClock::now(), SQLITE3_TEXT]],
                'resolveUnreached details',
                LogCategory::forClass(self::class),
            );
            if ($details->isFailure()) {
                $failure = $details;
                return false;
            }

            $listed = $this->runner->execute(
                'UPDATE "runtime"."job_listed_files"
                 SET state = :skipped,
                     reason_id = CASE WHEN :working_id IS NOT NULL AND (state = :processing OR media_file_id = :in_flight) THEN :working_id ELSE :reason_id END
                 WHERE job_id = :job_id AND state IN (0, 1)',
                [
                    ':skipped'    => [JobFileState::Skipped->value, SQLITE3_INTEGER],
                    ':processing' => [JobFileState::Processing->value, SQLITE3_INTEGER],
                    ':working_id' => [$workingId, $workingId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                    ':in_flight'  => [max(0, $inFlightMediaFileId) ?: -1, SQLITE3_INTEGER],
                    ':reason_id'  => [$reasonId, $reasonId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                    ':job_id'     => [$jobId, SQLITE3_INTEGER],
                ],
                'resolveUnreached list',
                LogCategory::forClass(self::class),
            );
            if ($listed->isFailure()) {
                $failure = $listed;
                return false;
            }

            return $listed->getValue();
        }, 'resolveUnreached');

        if ($swept === false) {
            return $this->failed('Could not sweep the files a run never reached: ', $failure);
        }
        if ($swept > 0) {
            $this->logger->verbose(sprintf('Marked %d unreached files of job %d skipped.', $swept, $jobId), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($swept, 'Unreached files swept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a file listed by its path the media_files id it was registered under. A run that
     * already lists that id keeps its row, and the path row is left for the terminal sweep.
     *
     * @return Result<int> How many rows took the id.
     */
    public function rebindPath(int $jobId, string $path, int $mediaFileId): Result
    {
        if ($jobId < 1 || $mediaFileId < 1 || PathNormalizer::isBlank($path)) {
            return Result::successWithInt(0, 'Nothing to rebind.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        $rebound = $this->inTransaction(function () use ($jobId, $path, $mediaFileId, &$failure): int|false {
            $listed = $this->listedRow($jobId, 0, $path);
            if ($listed->isFailure()) {
                $failure = $listed;
                return false;
            }
            $row = $listed->getValue();
            if ($row['seq'] < 1) {
                return 0;
            }
            $taken = $this->listedRow($jobId, $mediaFileId, '');
            if ($taken->isFailure()) {
                $failure = $taken;
                return false;
            }
            if ($taken->getValue()['seq'] > 0) {
                return 0;
            }

            $detail = $this->runner->execute(
                'UPDATE "runtime"."job_files" SET media_file_id = :media_file_id WHERE id = :job_file_id',
                [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER], ':job_file_id' => [$row['jobFileId'], SQLITE3_INTEGER]],
                'rebindPath detail',
                LogCategory::forClass(self::class),
            );
            if ($detail->isFailure()) {
                $failure = $detail;
                return false;
            }
            $listedId = $this->runner->execute(
                'UPDATE "runtime"."job_listed_files" SET media_file_id = :media_file_id WHERE job_id = :job_id AND seq = :seq',
                [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER], ':seq' => [$row['seq'], SQLITE3_INTEGER]],
                'rebindPath list',
                LogCategory::forClass(self::class),
            );
            if ($listedId->isFailure()) {
                $failure = $listedId;
                return false;
            }

            return 1;
        }, 'rebindPath');

        if ($rebound === false) {
            return $this->failed('Could not rebind a listed path: ', $failure);
        }

        return Result::successWithInt($rebound, 'Listed path rebound.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives the row of a file that moved while the run worked the library ID of the file at its new
     * place, so the run's list shows it there and once. The run lists it as `$mediaFileId`, or by
     * `$path` when that is 0.
     *
     * A run that lists the new ID already, or made that file itself, keeps both as they are, so it
     * works on no file twice.
     *
     * @return Result<bool> Whether the file is the run's to work on at its new place.
     */
    public function followFile(int $jobId, int $mediaFileId, string $path, int $newMediaFileId): Result
    {
        if ($jobId < 1 || $newMediaFileId < 1 || $mediaFileId === $newMediaFileId) {
            return Result::successWithBool(true, 'The list needs no change.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        $followed = $this->inTransaction(function () use ($jobId, $mediaFileId, $path, $newMediaFileId, &$failure): int|false {
            // The literal `media_file_id > 0` lets the planner seek the partial index.
            $taken = $this->runner->fetchScalarInt(
                'SELECT EXISTS (SELECT 1 FROM "runtime"."job_listed_files" WHERE media_file_id = :new AND job_id = :job_id AND media_file_id > 0)
                     OR EXISTS (SELECT 1 FROM "runtime"."job_files" WHERE new_media_file_id = :new AND job_id = :job_id AND new_media_file_id IS NOT NULL)',
                [':new' => [$newMediaFileId, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER]],
                'followFile taken',
                LogCategory::forClass(self::class),
            );
            $listed = $taken->isFailure() ? $taken : $this->listedRow($jobId, $mediaFileId, $path);
            if ($listed->isFailure()) {
                $failure = $listed;
                return false;
            }
            if ($taken->getValue() === 1) {
                return 0;
            }
            $row = $listed->getValue();
            if ($row['seq'] < 1) {
                return 1;
            }
            $new = [$newMediaFileId, SQLITE3_INTEGER];
            $steps = $row['jobFileId'] < 1 ? [] : [['UPDATE "runtime"."job_files" SET media_file_id = :new WHERE id = :id', [':new' => $new, ':id' => [$row['jobFileId'], SQLITE3_INTEGER]]]];
            $steps[] = ['UPDATE "runtime"."job_listed_files" SET media_file_id = :new WHERE job_id = :job_id AND seq = :seq', [':new' => $new, ':job_id' => [$jobId, SQLITE3_INTEGER], ':seq' => [$row['seq'], SQLITE3_INTEGER]]];
            foreach ($steps as [$sql, $bindings]) {
                /* sql-identifier: each statement is one of the two literals above */
                $written = $this->runner->execute($sql, $bindings, 'followFile', LogCategory::forClass(self::class));
                if ($written->isFailure()) {
                    $failure = $written;
                    return false;
                }
            }

            return 1;
        }, 'followFile');

        if ($followed === false) {
            return $this->failed('Could not list a moved file at its new place: ', $failure);
        }

        return Result::successWithBool($followed === 1, 'Moved file listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many of a run's files are in each state.
     *
     * @return Result<array<int, int>> Keyed by {@see JobFileState} code, every state present.
     */
    public function countByState(int $jobId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT state, COUNT(*) AS total FROM "runtime"."job_listed_files" WHERE job_id = :job_id GROUP BY state',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'countByState',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $counts = array_fill_keys(array_column(JobFileState::cases(), 'value'), 0);
        foreach ($rows->getValue() as $row) {
            $counts[RowCast::int($row['state'])] = RowCast::int($row['total']);
        }

        return Result::successWithArray($counts, 'File states counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A failed write named by what it was doing, carrying the statement's own message, or the
     * connection's when the transaction itself failed.
     *
     * @param Result<mixed>|null $failure
     * @return Result<never>
     */
    private function failed(string $what, ?Result $failure): Result
    {
        $cause = $failure?->getMessage() ?? $this->db->lastErrorMsg();

        return Result::databaseFailure($what . $cause)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs `$operation` under runtime.db's write lock.
     *
     * @template T
     * @param callable(): (T|false) $operation
     * @return T|false
     */
    private function inTransaction(callable $operation, string $context): mixed
    {
        return $this->transactions->runImmediateOn(RuntimeDatabase::SCHEMA_ALIAS, 'job_files', $operation, $context);
    }

    /**
     * The run's highest list position, 0 for a run with no files listed.
     *
     * @return Result<int>
     */
    private function lastSeq(int $jobId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT seq FROM "runtime"."job_listed_files" WHERE job_id = :job_id ORDER BY seq DESC',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'lastSeq',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithInt(RowCast::int($row->getValue()['seq'] ?? 0), '', LogLevel::Debug);
    }

    /**
     * Adds a file with a media_files id at `$seq`, unless the run lists it already.
     *
     * @return Result<int> 1 when added, 0 when it was listed.
     */
    private function insertListRow(int $jobId, int $seq, int $mediaFileId, ?int $jobFileId, ?int $unitId = null): Result
    {
        return $this->runner->execute(
            'INSERT OR IGNORE INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, job_file_id, unit_id)
             VALUES (:job_id, :seq, :media_file_id, :job_file_id, :unit_id)',
            [
                ':unit_id'       => [$unitId, $unitId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':job_id'        => [$jobId, SQLITE3_INTEGER],
                ':seq'           => [$seq, SQLITE3_INTEGER],
                ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER],
                ':job_file_id'   => [$jobFileId, $jobFileId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ],
            'insertListRow',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Adds a path with no media_files id at `$seq` and the `job_files` row that holds the
     * path, unless the run lists the path already.
     *
     * @return Result<int> 1 when added, 0 when it was listed.
     */
    private function insertPathRow(int $jobId, int $seq, string $path, ?int $unitId = null): Result
    {
        if (PathNormalizer::isBlank($path)) {
            return Result::successWithInt(0, '', LogLevel::Debug);
        }

        // The literal `media_file_id = 0` keeps the conflict on idx_job_files_job_path.
        $detail = $this->runner->execute(
            "INSERT OR IGNORE INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status, created_at)
             VALUES (:job_id, 0, :file_path, 'queued', :now)",
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':file_path' => [$path, SQLITE3_TEXT], ':now' => [DbClock::now(), SQLITE3_TEXT]],
            'insertPathRow detail',
            LogCategory::forClass(self::class),
        );
        if ($detail->isFailure() || $detail->getValue() === 0) {
            return $detail;
        }

        return $this->insertListRow($jobId, $seq, 0, (int) $this->db->lastInsertRowID(), $unitId);
    }

    /**
     * A file's list position, state and `job_files` row id, with a `seq` of 0 when the run
     * does not list it. A file with no media_files id is found by its path.
     *
     * @return Result<array{seq: int, state: int, jobFileId: int}>
     */
    private function listedRow(int $jobId, int $mediaFileId, string $path): Result
    {
        if ($mediaFileId > 0) {
            // The literal `media_file_id > 0` lets the planner seek the partial index.
            $row = $this->runner->fetchOne(
                'SELECT seq, state, job_file_id FROM "runtime"."job_listed_files"
                 WHERE media_file_id = :media_file_id AND job_id = :job_id AND media_file_id > 0',
                [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER]],
                'listedRow',
                LogCategory::forClass(self::class),
            );
        } else {
            // The path's job_files row is found on idx_job_files_job_path, and its list row on
            // idx_job_listed_files_path, which a planner with no statistics passes over for the
            // primary key's walk of the whole run.
            $row = $this->runner->fetchOne(
                '/* plan-audit-allow */ SELECT l.seq, l.state, l.job_file_id
                 FROM "runtime"."job_files" jf
                 JOIN "runtime"."job_listed_files" l INDEXED BY idx_job_listed_files_path ON l.job_id = jf.job_id AND l.job_file_id = jf.id AND l.media_file_id = 0
                 WHERE jf.job_id = :job_id AND jf.file_path = :file_path AND jf.media_file_id = 0',
                [':job_id' => [$jobId, SQLITE3_INTEGER], ':file_path' => [$path, SQLITE3_TEXT]],
                'listedRow by path',
                LogCategory::forClass(self::class),
            );
        }
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();

        return Result::successWithArray([
            'seq'       => RowCast::int($value['seq'] ?? 0),
            'state'     => RowCast::int($value['state'] ?? 0),
            'jobFileId' => RowCast::int($value['job_file_id'] ?? 0),
        ], '', LogLevel::Debug);
    }

    /**
     * The media_files id the run lists for the file at `$path`, or 0 when it lists none. A run
     * that constructs nothing for a file, such as one past its time limit, knows its path alone.
     *
     * @return Result<int>
     */
    private function listedIdOfPath(int $jobId, string $path): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COALESCE((SELECT mf.id FROM media_files mf
                 JOIN "runtime"."job_listed_files" l ON l.media_file_id = mf.id AND l.job_id = :job_id AND l.media_file_id > 0
                 WHERE mf.file_path = :file_path ORDER BY mf.id DESC LIMIT 1), 0)',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':file_path' => [PathNormalizer::normalize($path), SQLITE3_TEXT]],
            'listedIdOfPath',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Adds a resolved file the run's discovery never listed, at the end of the list.
     *
     * @return Result<int>
     */
    private function appendResolved(int $jobId, int $mediaFileId, JobFileState $state, ?int $reasonId, int $detailId): Result
    {
        $last = $this->lastSeq($jobId);
        if ($last->isFailure()) {
            return $last;
        }

        return $this->runner->execute(
            'INSERT INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, state, reason_id, job_file_id)
             VALUES (:job_id, :seq, :media_file_id, :state, :reason_id, :job_file_id)',
            [
                ':job_id'        => [$jobId, SQLITE3_INTEGER],
                ':seq'           => [$last->getValue() + 1, SQLITE3_INTEGER],
                ':media_file_id' => [max(0, $mediaFileId), SQLITE3_INTEGER],
                ':state'         => [$state->value, SQLITE3_INTEGER],
                ':reason_id'     => [$reasonId, $reasonId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':job_file_id'   => [$detailId > 0 ? $detailId : null, $detailId > 0 ? SQLITE3_INTEGER : SQLITE3_NULL],
            ],
            'appendResolved',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Writes a file's `job_files` row, updating `$detailId` or inserting one when it is 0.
     * The produced file is kept when the result names none.
     *
     * @return Result<int> The row id.
     */
    private function writeDetail(int $jobId, int $detailId, JobFileResult $result, ?string $reportJson): Result
    {
        $now = DbClock::now();
        $bindings = [
            ':status'            => [$result->status, SQLITE3_TEXT],
            ':matched'           => [$result->matched === null ? null : (int) $result->matched, $result->matched === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ':effect'            => [$result->effect?->value, $result->effect === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ':report_json'       => [$reportJson, $reportJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ':new_media_file_id' => [$result->newMediaFileId, $result->newMediaFileId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ':now'               => [$now, SQLITE3_TEXT],
        ];

        if ($detailId > 0) {
            $updated = $this->runner->execute(
                'UPDATE "runtime"."job_files" SET
                    status            = :status,
                    matched           = :matched,
                    effect            = :effect,
                    report_json       = :report_json,
                    new_media_file_id = COALESCE(:new_media_file_id, new_media_file_id),
                    created_at        = :now,
                    resolved_at       = :now
                 WHERE id = :id',
                $bindings + [':id' => [$detailId, SQLITE3_INTEGER]],
                'writeDetail update',
                LogCategory::forClass(self::class),
            );

            return $updated->isFailure() ? $updated : Result::successWithInt($detailId, '', LogLevel::Debug);
        }

        $inserted = $this->runner->execute(
            'INSERT INTO "runtime"."job_files"
                (job_id, media_file_id, file_path, new_media_file_id, status, matched, effect, report_json, created_at, resolved_at)
             VALUES
                (:job_id, :media_file_id, :file_path, :new_media_file_id, :status, :matched, :effect, :report_json, :now, :now)',
            $bindings + [
                ':job_id'        => [$jobId, SQLITE3_INTEGER],
                ':media_file_id' => [max(0, $result->mediaFileId), SQLITE3_INTEGER],
                ':file_path'     => [$result->path !== '' ? $result->path : null, $result->path !== '' ? SQLITE3_TEXT : SQLITE3_NULL],
            ],
            'writeDetail insert',
            LogCategory::forClass(self::class),
        );
        if ($inserted->isFailure()) {
            return $inserted;
        }

        return Result::successWithInt((int) $this->db->lastInsertRowID(), '', LogLevel::Debug);
    }

    /**
     * The run's id for a reason sentence, stored on first use.
     *
     * @param array<string, int> $reasons Sentences already interned in this transaction.
     * @return Result<int>
     */
    private function reasonId(int $jobId, string $summary, array &$reasons): Result
    {
        if (isset($reasons[$summary])) {
            return Result::successWithInt($reasons[$summary], '', LogLevel::Debug);
        }

        $found = $this->runner->fetchOne(
            'SELECT reason_id FROM "runtime"."job_file_reasons" WHERE job_id = :job_id AND summary = :summary',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':summary' => [$summary, SQLITE3_TEXT]],
            'reasonId find',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $id = RowCast::int($found->getValue()['reason_id'] ?? 0);

        if ($id < 1) {
            $next = $this->runner->fetchScalarInt(
                'SELECT COALESCE(MAX(reason_id), 0) + 1 FROM "runtime"."job_file_reasons" WHERE job_id = :job_id',
                [':job_id' => [$jobId, SQLITE3_INTEGER]],
                'reasonId next',
                LogCategory::forClass(self::class),
            );
            if ($next->isFailure()) {
                return $next;
            }
            $id = $next->getValue();
            $stored = $this->runner->execute(
                'INSERT INTO "runtime"."job_file_reasons" (job_id, reason_id, summary) VALUES (:job_id, :reason_id, :summary)',
                [':job_id' => [$jobId, SQLITE3_INTEGER], ':reason_id' => [$id, SQLITE3_INTEGER], ':summary' => [$summary, SQLITE3_TEXT]],
                'reasonId store',
                LogCategory::forClass(self::class),
            );
            if ($stored->isFailure()) {
                return $stored;
            }
        }

        $reasons[$summary] = $id;

        return Result::successWithInt($id, '', LogLevel::Debug);
    }
}

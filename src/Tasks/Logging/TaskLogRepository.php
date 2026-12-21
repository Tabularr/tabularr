<?php

declare(strict_types=1);

namespace App\Tasks\Logging;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\RowCast;

/**
 * Reads and writes task log output, both job-level and per-file, in runtime.db.
 *
 * - A job-level log is stored in runtime.job_logs, one row per row of the main jobs table.
 * - A per-file log is stored in runtime.job_files.raw_output.
 *
 * Both live in the prunable runtime.db, because raw output is bulk diagnostics rather than
 * durable history.
 */
class TaskLogRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(MainDatabase $mainDatabase, private readonly LoggerInterface $logger, private readonly SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    // Writes.


    /**
     * Replace the job-level log in runtime.job_logs with this payload, keeping the lines the
     * background runner wrote into it during the run.
     *
     * It is the first write for a job, and the batch pipeline's own write in
     * {@see \App\Tasks\Cli\BatchTaskFinalizer::finalize()}. Anything written for the same job
     * afterwards goes through {@see appendJobLog()}, because this one discards what the
     * worker stored before. See the reasoning there. The runner's lines, which
     * {@see appendRunnerLine()} stored, are merged in by time through {@see JobLogInterleave}.
     */
    public function writeJobLog(int $jobId, string $rawOutput): void
    {
        if (trim($rawOutput) === '') {
            return;
        }
        $this->logger->debug('writeJobLog: jobId=' . $jobId . ' size=' . strlen($rawOutput), LogCategory::forClass(self::class));

        $this->storeMerged(
            $jobId,
            static fn(string $stored): string => JobLogInterleave::merge(
                JobLogInterleave::entriesOf($stored, LogChannel::TASK_STALL),
                $rawOutput,
            ),
            'writeJobLog',
        );
    }

    /**
     * Add more job-level output to runtime.job_logs, keeping whatever is already there.
     *
     * A job's capture buffer is flushed twice on the batch path. The batch pipeline flushes
     * it in {@see \App\Tasks\Cli\BatchTaskFinalizer::finalize()}, and
     * {@see \App\Tasks\Execution\TaskWorkerService} flushes again at teardown so a system
     * task, which never reaches the finalizer, gets one at all. `flushJobLogBuffer()` drains
     * the buffer and the capture sink stays live, so everything logged between the two
     * flushes is a second, smaller payload for the same job: the finalizer's closing debug
     * line, the worker's terminal bookkeeping, and any warning in between. Sending that
     * through the replacing upsert would overwrite a batch job's whole captured log, up to
     * 20,000 lines, with its own footer.
     *
     * The payload is merged with what is stored by time, through {@see JobLogInterleave}.
     * The stored log can hold lines the background runner wrote while the worker waited,
     * which are older than the end of the payload, and a plain append would put them ahead
     * of every line the worker captured.
     *
     * It is bounded by construction: a job is flushed at most twice, and the capture buffer
     * it comes from is line-capped by {@see \App\Core\Logging\TaskLogCapture}.
     */
    public function appendJobLog(int $jobId, string $rawOutput): void
    {
        if (trim($rawOutput) === '') {
            return;
        }
        $this->logger->debug('appendJobLog: jobId=' . $jobId . ' size=' . strlen($rawOutput), LogCategory::forClass(self::class));

        $this->storeMerged(
            $jobId,
            static fn(string $stored): string => JobLogInterleave::merge($stored, $rawOutput),
            'appendJobLog',
        );
    }

    /**
     * Adds one line the background runner wrote about a running job to the end of its log.
     *
     * It is one statement, so it needs no transaction and never waits behind the worker's
     * merge for longer than that merge's own write. The worker's next flush merges the line
     * among its own by time.
     */
    public function appendRunnerLine(int $jobId, string $line): void
    {
        if (trim($line) === '') {
            return;
        }

        // Unqualified `raw_output` on the right-hand side is the existing row's value, where
        // `excluded.` is the proposed one, so this keeps what is there and adds after it.
        // The CASE keeps a first write through this path from opening the log with a blank
        // line.
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."job_logs" (job_id, raw_output, created_at)
             VALUES (:job_id, :raw_output, CURRENT_TIMESTAMP)
             ON CONFLICT(job_id) DO UPDATE SET
                 raw_output = CASE
                                  WHEN TRIM(COALESCE(raw_output, \'\')) = \'\' THEN excluded.raw_output
                                  ELSE raw_output || char(10) || excluded.raw_output
                              END,
                 created_at = CURRENT_TIMESTAMP',
        );
        if ($stmt === false) {
            $this->logger->error('appendRunnerLine prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return;
        }

        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':raw_output', $line, SQLITE3_TEXT);

        $writeResult = $this->sqliteStatementRunner->executeWrite($stmt, 'TaskLogRepository appendRunnerLine');
        if ($writeResult === false) {
            $this->logger->error('appendRunnerLine execute failed for jobId=' . $jobId . ': ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return;
        }
        $writeResult->finalize();
    }

    /**
     * Reads the stored log, merges the payload into it and writes the result in one
     * transaction, a savepoint when the connection is already in one, so a runner line
     * written meanwhile waits for the write rather than being lost to it. A failed read or
     * write leaves the stored log as it was.
     *
     * @param \Closure(string): string $merge The log to store, given the one stored now.
     */
    private function storeMerged(int $jobId, \Closure $merge, string $context): void
    {
        $runner = $this->sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $stored = $runner->runSavepointOn(RuntimeDatabase::SCHEMA_ALIAS, 'job_logs', function () use ($jobId, $merge, $context): Result {
            $read = $this->sqliteStatementRunner->fetchOne(
                'SELECT raw_output FROM "runtime"."job_logs" WHERE job_id = :id',
                [':id' => [$jobId, SQLITE3_INTEGER]],
                $context,
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                // The statement runner has logged why.
                return Result::databaseFailure($context . ': the stored log could not be read.');
            }
            $row = $read->getValue();
            $current = is_array($row) ? RowCast::string($row['raw_output'] ?? '') : '';

            return $this->upsertJobLog($jobId, $merge($current), $context)
                ? Result::success()
                : Result::databaseFailure($context . ': the log could not be stored.');
        }, 'TaskLogRepository ' . $context);
        if ($stored->isFailure()) {
            $this->logger->debug($stored->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /** Stores `$rawOutput` as the job's whole log, and returns whether it was written. */
    private function upsertJobLog(int $jobId, string $rawOutput, string $context): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."job_logs" (job_id, raw_output, created_at)
             VALUES (:job_id, :raw_output, CURRENT_TIMESTAMP)
             ON CONFLICT(job_id) DO UPDATE SET
                 raw_output = excluded.raw_output,
                 created_at = CURRENT_TIMESTAMP',
        );
        if ($stmt === false) {
            $this->logger->error($context . ' prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':raw_output', $rawOutput, SQLITE3_TEXT);

        $writeResult = $this->sqliteStatementRunner->executeWrite($stmt, 'TaskLogRepository ' . $context);
        if ($writeResult === false) {
            $this->logger->error($context . ' execute failed for jobId=' . $jobId . ': ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $writeResult->finalize();

        return true;
    }

    /**
     * Write per-file log output directly on the runtime.job_files row, after the file is
     * processed and its job_files row exists.
     *
     * It returns a Result so the caller can tell a persisted log, which earns the matching
     * {@see FileLogMarker} in the job log, from a failed write, where the per-file text is
     * folded into the job log instead so nothing is lost. An empty payload is a no-op
     * success.
     *
     * @param int $jobFileId Primary key of the runtime.job_files row.
     * @param int|null $jobId the job id, informational and stored in case of migration
     * @param int|null $mediaFileId File id (informational).
     * @param string $rawOutput Log text to store.
     * @return Result<null>
     */
    public function writeFileLog(int $jobFileId, ?int $jobId, ?int $mediaFileId, string $rawOutput): Result
    {
        if (trim($rawOutput) === '') {
            return Result::success('writeFileLog: nothing to store.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->debug('writeFileLog: jobFileId=' . $jobFileId . ' size=' . strlen($rawOutput), LogCategory::forClass(self::class));

        $stmt = $this->db->prepare(
            'UPDATE "runtime"."job_files" SET raw_output = :raw_output, created_at = CURRENT_TIMESTAMP WHERE id = :id',
        );
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'writeFileLog prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':id', $jobFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':raw_output', $rawOutput, SQLITE3_TEXT);

        $writeResult = $this->sqliteStatementRunner->executeWrite($stmt, 'TaskLogRepository writeFileLog');
        if ($writeResult === false) {
            return Result::databaseFailure('writeFileLog execute failed for jobFileId=' . $jobFileId . '.')->withCategory(LogCategory::forClass(self::class));
        }
        $writeResult->finalize();
        if ($this->db->changes() === 0) {
            return Result::databaseFailure('File log is not stored for jobFileId=' . $jobFileId . ': no row is updated.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('File log stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Batched sibling of {@see writeFileLog()} for the deferred-resolution flush. It wraps
     * the per-file `raw_output` UPDATEs in one transaction, so the batch costs one fsync, on
     * the task_logs connection, reusing a single prepared statement across entries.
     *
     * Each write is independent and best-effort. One row's failure is recorded as `false`
     * for that entry, so the caller folds its text into the job log instead of dropping a
     * marker, and it never aborts the others. The transaction still commits the successful
     * writes, which preserves the no-loss guarantee.
     *
     * @param list<array{jobFileId: int, rawOutput: string}> $entries
     * @return Result<array<int, bool>> per-entry success flag, keyed by the entry's index.
     */
    public function writeFileLogBatch(array $entries): Result
    {
        if ($entries === []) {
            return Result::successWithArray([], 'writeFileLogBatch: nothing to store.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<int, bool> $results */
        $results = [];

        $runner = $this->sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $committed = $runner->runImmediateOn(
            RuntimeDatabase::SCHEMA_ALIAS,
            'job_files',
            function () use ($entries, &$results): bool {
                $stmt = $this->db->prepare(
                    'UPDATE "runtime"."job_files" SET raw_output = :raw_output, created_at = CURRENT_TIMESTAMP WHERE id = :id',
                );
                if ($stmt === false) {
                    $this->logger->error('writeFileLogBatch prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                    return false; // abort → rollback
                }

                foreach ($entries as $i => $entry) {
                    $results[$i] = false;
                    if ($entry['jobFileId'] < 1 || trim($entry['rawOutput']) === '') {
                        continue;
                    }
                    $stmt->reset();
                    $stmt->clear();
                    $stmt->bindValue(':id', $entry['jobFileId'], SQLITE3_INTEGER);
                    $stmt->bindValue(':raw_output', $entry['rawOutput'], SQLITE3_TEXT);
                    $writeResult = $stmt->execute();
                    if ($writeResult === false) {
                        $this->logger->warning('writeFileLogBatch write failed for jobFileId ' . $entry['jobFileId'] . ': ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                        continue;
                    }
                    $writeResult->finalize();
                    if ($this->db->changes() === 0) {
                        $this->logger->warning('File log is not stored for jobFileId=' . $entry['jobFileId'] . ': no row is updated.', LogCategory::forClass(self::class));
                        continue;
                    }
                    $results[$i] = true;
                }

                return true; // commit
            },
            'writeFileLogBatch',
        );

        if ($committed === false) {
            return Result::databaseFailure('writeFileLogBatch transaction failed: ' . CountFormatter::withNoun(count($entries), 'file log', 'file logs') . ' not stored.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($results, 'writeFileLogBatch stored ' . CountFormatter::withNoun(count(array_filter($results)), 'file log', 'file logs') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    // Reads.
    //
    // Every read strips ANSI color through {@see DisplayUtils::stripColor()}. The sinks keep
    // it out of newly captured output, older rows still hold the escape bytes, and the
    // task-log modal renders stored text verbatim. Stripping on the way out rather than
    // migrating the table cleans the backlog for free and covers the per-file branch, which
    // bypasses {@see TaskLogStitcher}.

    /** @return Result<string> */
    public function getJobLog(int $jobId): Result
    {
        $this->logger->debug('getJobLog: jobId=' . $jobId, LogCategory::forClass(self::class));

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT raw_output FROM "runtime"."job_logs" WHERE job_id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'getJobLog',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithString('', 'No job log for jobId=' . $jobId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(DisplayUtils::stripColor(RowCast::string($row['raw_output'])), 'Job log loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Returns saved file output before the job log is finalized, within the display byte cap.
     * @return Result<string>
     */
    public function getAvailableFileLogs(int $jobId): Result
    {
        $text = '';
        $result = $this->sqliteStatementRunner->fetchUntil(
            'SELECT COALESCE(jf.file_path, mf.file_path, \'\') AS file_path, jf.raw_output
             FROM "runtime"."job_files" jf
             LEFT JOIN media_files mf ON mf.id = jf.media_file_id
             WHERE jf.job_id = :job_id AND jf.raw_output IS NOT NULL
             ORDER BY jf.id',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'getAvailableFileLogs',
            static function (array $row) use (&$text): bool {
                $output = DisplayUtils::stripColor(RowCast::string($row['raw_output']));
                if (trim($output) === '') {
                    return true;
                }
                $section = 'File: ' . RowCast::string($row['file_path']) . "\n" . $output . "\n";
                $remaining = SettingsRegistry::TASK_LOG_STITCH_MAX_BYTES - strlen($text);
                if (strlen($section) > $remaining) {
                    $text .= mb_strcut($section, 0, max(0, $remaining), 'UTF-8') . "\n(saved output truncated)\n";
                    return false;
                }
                $text .= $section;
                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }
        return Result::successWithString($text);
    }

    /** @return Result<string> */
    public function getFileLog(int $jobFileId): Result
    {
        $this->logger->debug('getFileLog: jobFileId=' . $jobFileId, LogCategory::forClass(self::class));

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT raw_output FROM "runtime"."job_files" WHERE id = :id',
            [':id' => [$jobFileId, SQLITE3_INTEGER]],
            'getFileLog',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithString('', 'No file log for jobFileId=' . $jobFileId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(DisplayUtils::stripColor(RowCast::string($row['raw_output'])), 'File log loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<string> */
    public function getLatestFileLogForJobAndMediaFile(int $jobId, int $mediaFileId): Result
    {
        $this->logger->debug('getLatestFileLogForJobAndMediaFile: jobId=' . $jobId . ' mediaFileId=' . $mediaFileId, LogCategory::forClass(self::class));

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT raw_output
             FROM "runtime"."job_files"
             WHERE job_id = :job_id
               AND media_file_id = :media_file_id
               AND media_file_id > 0
               AND raw_output IS NOT NULL
             ORDER BY id DESC',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'getLatestFileLogForJobAndMediaFile',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithString('', 'No file log for jobId=' . $jobId . ' mediaFileId=' . $mediaFileId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(DisplayUtils::stripColor(RowCast::string($row['raw_output'])), 'File log loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Return the subset of the given job_files ids that have a non-null raw_output entry. It
     * marks rows as having a log in the task monitor's file list.
     *
     * @param int[] $jobFileIds
     * @return Result<list<int>>
     */
    public function getFileHistoryIdsWithLogs(array $jobFileIds): Result
    {
        if ($jobFileIds === []) {
            return Result::successWithArray([], 'No job file IDs provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->debug('getFileHistoryIdsWithLogs: count=' . count($jobFileIds), LogCategory::forClass(self::class));

        // Chunked: one placeholder per id exceeds SQLITE_MAX_VARIABLE_NUMBER, which is
        // 32766, on a large run, and builds a multi-megabyte SQL string to do it.
        $ids = [];
        foreach (array_chunk(array_values($jobFileIds), 500) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $chunkResult = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT id FROM "runtime"."job_files" WHERE id IN (' . $in->sql . ') AND raw_output IS NOT NULL',
                $in->bindings,
                'getFileHistoryIdsWithLogs',
                LogCategory::forClass(self::class),
            );
            if ($chunkResult->isFailure()) {
                return $chunkResult;
            }

            foreach ($chunkResult->getValue() as $id) {
                $ids[] = $id;
            }
        }

        return Result::successWithArray($ids, 'File history IDs loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Of the given job ids, those with captured output somewhere: a job-level log row, or
     * per-file output the job log stitches in.
     *
     * The dashboard asks this once per page, so the Logs button is dimmed on a job that
     * captured nothing, where a system scan's log modal would otherwise open showing only
     * its own header. Both tables live in the attached runtime.db, so this stays one query on
     * one connection.
     *
     * @param list<int> $jobIds
     * @return Result<list<int>>
     */
    public function jobIdsWithLogs(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No job IDs provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->debug('jobIdsWithLogs: count=' . count($jobIds), LogCategory::forClass(self::class));

        $in = SqlFragment::placeholders(array_values($jobIds), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return $this->sqliteStatementRunner->fetchColumnList(
            'SELECT job_id FROM "runtime"."job_logs"
             WHERE job_id IN (' . $in->sql . ') AND TRIM(COALESCE(raw_output, \'\')) <> \'\'
             UNION
             SELECT job_id FROM "runtime"."job_files"
             WHERE job_id IN (' . $in->sql . ') AND TRIM(COALESCE(raw_output, \'\')) <> \'\'',
            $in->bindings,
            'jobIdsWithLogs',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Batch-load the per-file output, plus the input file's path for the section header, for
     * a set of runtime.job_files row ids. {@see TaskLogStitcher} uses it to expand every
     * {@see FileLogMarker} in a job log with one query instead of a lookup per marker.
     *
     * The header path is derived from the row's original `media_file_id` through a JOIN to
     * `media_files`, which is durable and on the same connection, because runtime.db is
     * attached to the main library database. It does not use `job_files.file_path`, a
     * discovery-only placeholder that is null once a file has an identity, and it does not
     * fall back to `new_media_file_id`. The header names the file that was processed, so an
     * unresolvable path yields an empty string, and the header shows without a path rather
     * than with a misleading output path.
     *
     * An id with no stored output, never written or pruned from runtime.db, is absent from
     * the returned map. The stitcher renders a placeholder for those, so a pruned log is
     * distinguishable from a run that did nothing.
     *
     * @param int[] $jobFileIds
     * @return Result<array<int, array{file_path: string, raw_output: string}>>
     *         map of job_files id => {file_path, raw_output}
     */
    public function getFileLogsByIds(array $jobFileIds): Result
    {
        if ($jobFileIds === []) {
            return Result::successWithArray([], 'No job file IDs provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->debug('getFileLogsByIds: count=' . count($jobFileIds), LogCategory::forClass(self::class));

        // Chunked, and streamed per chunk. One placeholder per id exceeds
        // SQLITE_MAX_VARIABLE_NUMBER, which is 32766, on a large run: a 34,000-file job
        // fails to prepare at all, degrading every marker to the "no longer available"
        // placeholder. Materializing the rows would also hold a second copy of the per-file
        // output alongside the map being built.
        $map = [];
        foreach (array_chunk(array_values($jobFileIds), 500) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $streamResult = $this->sqliteStatementRunner->fetchUntil(
                'SELECT jf.id AS id,
                        COALESCE(mf.file_path, \'\') AS file_path,
                        jf.raw_output AS raw_output
                 FROM "runtime"."job_files" jf
                 LEFT JOIN media_files mf ON mf.id = jf.media_file_id
                 WHERE jf.id IN (' . $in->sql . ') AND jf.raw_output IS NOT NULL',
                $in->bindings,
                'getFileLogsByIds',
                static function (array $row) use (&$map): bool {
                    $map[RowCast::int($row['id'])] = [
                        'file_path'  => RowCast::string($row['file_path'] ?? ''),
                        'raw_output' => DisplayUtils::stripColor(RowCast::string($row['raw_output'])),
                    ];

                    return true;
                },
                LogCategory::forClass(self::class),
            );
            if ($streamResult->isFailure()) {
                return $streamResult;
            }
        }

        return Result::successWithArray($map, 'File logs loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

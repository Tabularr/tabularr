<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\HeldOutputTemps;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\AcceptStagedOutput;

/**
 * The `staged_outputs` table, originals whose verified outputs wait for Accept or Reject,
 * and the rejections a user asked a task to remember.
 *
 * The table grows only while files wait for a decision and shrinks with each one, so a
 * whole-table read is bounded by what the user has left undecided, never by the library.
 * A rejection is a `task_processed_files` row with status {@see REJECTED_STATUS}, which the
 * processed memory does not count as processed. See docs/TASK_ENGINE.md "Staged output".
 */
class StagedOutputRepository implements HeldOutputTemps
{
    private const string CATEGORY = self::class;

    /**
     * The review reason of a row a run records before it installs its output at once, which stays
     * only when that install did not finish. While the run that wrote it is still working, its
     * install may be moving the files, so {@see idsBeingAccepted()} keeps Accept and Reject off it.
     */
    public const string INSTALL_UNFINISHED = 'The run stopped or failed while it put this output in place, so part of it may already be in the folder. Accept puts the rest in place, and Reject puts back everything the run moved, so the folder holds the original and its files as it did before.';

    /** The `task_processed_files.status` of a file whose task skips it because it was rejected. */
    public const string REJECTED_STATUS = 'rejected';

    /** The status a live run writes for a file it evaluated, which Accept writes for it. */
    private const string ACCEPTED_STATUS = 'evaluated';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records that a run holds these outputs for the original, and returns the new row id.
     *
     * The unique key on task and file refuses a second row, which is the database's half of
     * the rule that two outputs never pile up for one file. A refused row is a failure, so
     * the caller deletes the output it could not record. `$reviewReason` says why a task
     * staged an output it was unsure of, and is null when Finished Output at Always Wait is the reason.
     *
     * @param list<StagedFile> $files
     * @return Result<int>
     */
    public function stage(
        int         $jobId,
        string      $taskKey,
        int         $mediaFileId,
        string      $sourcePath,
        int         $sourceSize,
        int         $sourceMtime,
        array       $files,
        ?FileReport $report,
        int         $bytes,
        ?string     $reviewReason = null,
    ): Result {
        $outputsJson = StagedOutput::filesToJson($files);
        if ($outputsJson === null) {
            return Result::invalidJsonFailure('Could not encode staged_outputs.outputs_json as JSON: ' . json_last_error_msg());
        }

        $insertResult = $this->sqliteStatementRunner->execute(
            'INSERT INTO staged_outputs
                (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, report_json, bytes, staged_at, review_reason)
             VALUES (:job, :task, :file, :source, :size, :mtime, :outputs, :report, :bytes, :at, :reason)
             ON CONFLICT (task_key, media_file_id) DO NOTHING',
            [
                ':job'     => [$jobId, SQLITE3_INTEGER],
                ':task'    => [$taskKey, SQLITE3_TEXT],
                ':file'    => [$mediaFileId, SQLITE3_INTEGER],
                ':source'  => [$sourcePath, SQLITE3_TEXT],
                ':size'    => [$sourceSize, SQLITE3_INTEGER],
                ':mtime'   => [$sourceMtime, SQLITE3_INTEGER],
                ':outputs' => [$outputsJson, SQLITE3_TEXT],
                ':report'  => [$report?->toJson(), $report === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':bytes'   => [$bytes, SQLITE3_INTEGER],
                ':at'      => [DbClock::now(), SQLITE3_TEXT],
                ':reason'  => [$reviewReason, $reviewReason === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'stage',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($insertResult->isFailure()) {
            return $insertResult;
        }
        if ($insertResult->getValue() === 0) {
            return Result::logicFailure(
                'This task already holds a staged output for ' . LogText::path($sourcePath) . '.',
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $idResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT id FROM staged_outputs WHERE task_key = :task AND media_file_id = :file',
            [':task' => [$taskKey, SQLITE3_TEXT], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'stage id',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($idResult->isFailure()) {
            return $idResult;
        }

        return Result::successWithInt($idResult->getValue(), 'Output staged.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The ids of the originals this task holds staged output for, as a set, so one read
     * serves a whole run's skip check.
     *
     * @return Result<array<int, true>>
     */
    public function stagedFileIdsForTask(string $taskKey): Result
    {
        $listResult = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT media_file_id FROM staged_outputs WHERE task_key = :task',
            [':task' => [$taskKey, SQLITE3_TEXT]],
            'stagedFileIdsForTask',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $ids = [];
        foreach ($listResult->getValue() as $id) {
            $ids[$id] = true;
        }

        return Result::successWithArray($ids, 'Staged file IDs loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Every row waiting for a decision, newest first. The table holds only what the user has
     * left undecided, so reading all of it is bounded by that and never by the library.
     *
     * @return Result<list<StagedOutput>>
     */
    public function listWaiting(): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT * FROM staged_outputs ORDER BY staged_at DESC, id DESC',
            [],
            'listWaiting',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $outputs = [];
        foreach ($rowsResult->getValue() as $row) {
            $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $outputs[] = $decoded->getValue();
        }

        return Result::successWithArray($outputs, 'Staged outputs listed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * How many originals wait for a decision, for the top bar. A row whose own run is putting its
     * output in place right now waits for nobody, so it is not counted, as
     * {@see idsBeingInstalled()} tells it.
     *
     * @return Result<int>
     */
    public function countWaiting(): Result
    {
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        return $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(*) FROM staged_outputs s
              WHERE NOT (s.review_reason = :installing AND EXISTS (
                    SELECT 1 FROM jobs j WHERE j.id = s.job_id AND j.status NOT IN (" . JobLifecycle::terminalSqlList() . ')))',
            [':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT]],
            'countWaiting',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Writes a row's files again, as {@see StagedInstallPreparer} brought them up to date before
     * the install, so a run that stops partway leaves a row that names every file it moves.
     *
     * @param list<StagedFile> $files
     * @return Result<int> The rows changed.
     */
    public function replaceFiles(int $id, array $files): Result
    {
        $outputsJson = StagedOutput::filesToJson($files);
        if ($outputsJson === null) {
            return Result::invalidJsonFailure('Could not encode staged_outputs.outputs_json as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->execute(
            'UPDATE staged_outputs SET outputs_json = :outputs WHERE id = :id',
            [':outputs' => [$outputsJson, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'replaceFiles',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * How many files each of these runs still has waiting, keyed by job id. A run with none
     * is left out.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, int>>
     */
    public function countsByJob(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No runs to count.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $jobIdsJson = Json::encodeValue(array_values($jobIds));
        if ($jobIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT job_id, COUNT(*) AS waiting FROM staged_outputs
             WHERE job_id IN (SELECT value FROM json_each(:ids)) GROUP BY job_id',
            [':ids' => [$jobIdsJson, SQLITE3_TEXT]],
            'countsByJob',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $counts = [];
        foreach ($rowsResult->getValue() as $row) {
            $counts[RowCast::int($row['job_id'] ?? null)] = RowCast::int($row['waiting'] ?? null);
        }

        return Result::successWithArray($counts, 'Staged counts loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The size of every output waiting for a decision, for the size warning. It reads the
     * recorded sizes and never walks the disk.
     *
     * @return Result<int>
     */
    public function totalBytes(): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COALESCE(SUM(bytes), 0) FROM staged_outputs',
            [],
            'totalBytes',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return Result<StagedOutput|null> */
    public function find(int $id): Result
    {
        $rowResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM staged_outputs WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'find',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowResult->isFailure()) {
            return $rowResult;
        }
        $row = $rowResult->getValue();

        if ($row === null) {
            return Result::successWithNullableObject(null, StagedOutput::class, 'Staged output read.', LogLevel::Debug);
        }
        $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        return Result::successWithNullableObject($decoded->getValue(), StagedOutput::class, 'Staged output read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The row of `$taskKey` that waits for library file `$mediaFileId`, or null when none does. The
     * unique key on the two answers it, so a question about one file never reads the whole table.
     *
     * @return Result<StagedOutput|null>
     */
    public function findWaitingFor(string $taskKey, int $mediaFileId): Result
    {
        $rowResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM staged_outputs WHERE task_key = :task AND media_file_id = :file',
            [':task' => [$taskKey, SQLITE3_TEXT], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'findWaitingFor',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowResult->isFailure()) {
            return $rowResult;
        }
        $row = $rowResult->getValue();
        if ($row === null) {
            return Result::successWithNullableObject(null, StagedOutput::class, 'No staged output waits for the file.', LogLevel::Debug);
        }
        $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }

        return Result::successWithNullableObject($decoded->getValue(), StagedOutput::class, 'Staged output read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The rows with these ids, in id order. An id with no row is left out, because another
     * decision already removed it.
     *
     * @param list<int> $ids
     * @return Result<list<StagedOutput>>
     */
    public function findMany(array $ids): Result
    {
        $idsJson = Json::encodeValue(array_values($ids));
        if ($idsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT * FROM staged_outputs WHERE id IN (SELECT value FROM json_each(:ids)) ORDER BY id',
            [':ids' => [$idsJson, SQLITE3_TEXT]],
            'findMany',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $outputs = [];
        foreach ($rowsResult->getValue() as $row) {
            $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $outputs[] = $decoded->getValue();
        }

        return Result::successWithArray($outputs, 'Staged outputs read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The staged rows an Accept run that has not finished covers, and the rows a run recorded
     * before installing its own output at once while that run has not finished, as a set. Reject
     * and a second Accept leave these alone, because the run may already be moving their files.
     * Accept is the only task whose plan names staged rows, a run's own install is told by its
     * {@see INSTALL_UNFINISHED} reason, and active runs are few.
     *
     * @return Result<array<int, true>>
     */
    public function idsBeingAccepted(): Result
    {
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $listResult = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT DISTINCT CAST(json_extract(e.value, '$.staged_id') AS INTEGER)
               FROM jobs j, json_each(j.plan_json, '$.entries') e
              WHERE j.status NOT IN (" . JobLifecycle::terminalSqlList() . ")
                AND j.task_key = :task
                AND json_valid(j.plan_json)
             UNION
             SELECT s.id
               FROM staged_outputs s
               JOIN jobs j ON j.id = s.job_id
              WHERE s.review_reason = :installing
                AND j.status NOT IN (" . JobLifecycle::terminalSqlList() . ")",
            [
                ':task'       => [$this->taskRegistry->keyFor(AcceptStagedOutput::class), SQLITE3_TEXT],
                ':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT],
            ],
            'idsBeingAccepted',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $ids = [];
        foreach ($listResult->getValue() as $id) {
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return Result::successWithArray($ids, 'Rows being accepted loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The rows a run recorded before it installs its own output at once, as a set, while that run
     * has not ended. Such a row is the record of an install going on now, so the Staged Files page
     * labels it Installing and counts it neither as waiting nor as needing a look. Once its run has
     * ended, a row that is still there is a stopped install waiting for Accept or Reject.
     *
     * @return Result<array<int, true>>
     */
    public function idsBeingInstalled(): Result
    {
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $listResult = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT s.id
               FROM staged_outputs s
               JOIN jobs j ON j.id = s.job_id
              WHERE s.review_reason = :installing
                AND j.status NOT IN (" . JobLifecycle::terminalSqlList() . ')',
            [':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT]],
            'idsBeingInstalled',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $ids = [];
        foreach ($listResult->getValue() as $id) {
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return Result::successWithArray($ids, 'Rows being installed loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The keys of the trash paths the rows name for the files they send to the trash, as a set.
     * Record Trash Moves leaves an owed record of one of these paths alone, because the row's
     * Accept or Reject settles that move, as docs/FILE_RESTORE.md "A join stopped while it
     * installs" says.
     *
     * @return Result<array<string, true>>
     */
    public function heldTrashPathKeys(): Result
    {
        $rows = $this->listWaiting();
        if ($rows->isFailure()) {
            return $rows;
        }
        $keys = [];
        foreach ($rows->getValue() as $row) {
            foreach ($row->files as $file) {
                if (in_array($file->role, [StagedFileRole::Archive, StagedFileRole::ReplacedPart], true) && $file->finalPath !== '') {
                    $keys[PathNormalizer::onDiskKey($file->finalPath)] = true;
                }
            }
        }

        return Result::successWithArray($keys, 'Trash paths of staged rows loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Remove a row once its outputs were installed or deleted.
     *
     * @return Result<int> The rows removed, 0 when another decision got there first.
     */
    public function delete(int $id): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM staged_outputs WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Keeps what a row needs to wait for Accept again, before Reject deletes it. A second Reject
     * of a row whose first one failed part way replaces the snapshot.
     *
     * @return Result<int>
     */
    public function keepRejectedOutput(StagedOutput $output): Result
    {
        $outputsJson = StagedOutput::filesToJson($output->files);
        if ($outputsJson === null) {
            return Result::invalidJsonFailure('Could not encode staged_output_rejections.outputs_json as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->execute(
            'INSERT OR REPLACE INTO staged_output_rejections
                (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, report_json, bytes, staged_at, review_reason, rejected_at)
             VALUES (:job, :task, :file, :source, :size, :mtime, :outputs, :report, :bytes, :staged, :reason, :at)',
            [
                ':job'     => [$output->jobId, SQLITE3_INTEGER],
                ':task'    => [$output->taskKey, SQLITE3_TEXT],
                ':file'    => [$output->mediaFileId, SQLITE3_INTEGER],
                ':source'  => [$output->sourcePath, SQLITE3_TEXT],
                ':size'    => [$output->sourceSize, SQLITE3_INTEGER],
                ':mtime'   => [$output->sourceMtime, SQLITE3_INTEGER],
                ':outputs' => [$outputsJson, SQLITE3_TEXT],
                ':report'  => [$output->report?->toJson(), $output->report === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':bytes'   => [$output->bytes, SQLITE3_INTEGER],
                ':staged'  => [$output->stagedAt, SQLITE3_TEXT],
                ':reason'  => [$output->reviewReason, $output->reviewReason === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':at'      => [DbClock::now(), SQLITE3_TEXT],
            ],
            'keepRejectedOutput',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * The snapshot of a rejected output as the row it was, or null. Its `id` is 0, because the
     * row it came from is gone.
     *
     * @return Result<StagedOutput|null>
     */
    public function findRejectedOutput(int $jobId, int $mediaFileId): Result
    {
        $rowResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM staged_output_rejections WHERE job_id = :job AND media_file_id = :file',
            [':job' => [$jobId, SQLITE3_INTEGER], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'findRejectedOutput',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowResult->isFailure()) {
            return $rowResult;
        }
        $row = $rowResult->getValue();
        if ($row === null) {
            return Result::successWithNullableObject(null, StagedOutput::class, 'No rejected output.', LogLevel::Debug);
        }

        $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }

        return Result::successWithNullableObject($decoded->getValue(), StagedOutput::class, 'Rejected output read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<int> The rows removed. */
    public function deleteRejectedOutput(int $jobId, int $mediaFileId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM staged_output_rejections WHERE job_id = :job AND media_file_id = :file',
            [':job' => [$jobId, SQLITE3_INTEGER], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'deleteRejectedOutput',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Drops a snapshot no copy backs, because the outputs went off disk with no trash set.
     *
     * @return Result<int> The rows removed.
     */
    public function dropRejectedOutputWithoutCopies(int $jobId, int $mediaFileId): Result
    {
        return $this->sqliteStatementRunner->execute(
            "DELETE FROM staged_output_rejections
              WHERE job_id = :job AND media_file_id = :file
                AND NOT EXISTS (SELECT 1 FROM task_trash_copies c
                                 WHERE c.job_id = :job AND c.media_file_id = :file AND c.role = 'rejected')",
            [':job' => [$jobId, SQLITE3_INTEGER], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'dropRejectedOutputWithoutCopies',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Whether an output of this task waits for a decision on this file. A file a scan read
     * again has a new row at the same path, so the path counts as the same file.
     *
     * @return Result<int> 1 when one waits.
     */
    public function isWaiting(string $taskKey, int $mediaFileId, string $sourcePath): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM staged_outputs WHERE task_key = :task AND (media_file_id = :file OR source_path = :path))',
            [':task' => [$taskKey, SQLITE3_TEXT], ':file' => [$mediaFileId, SQLITE3_INTEGER], ':path' => [$sourcePath, SQLITE3_TEXT]],
            'isWaiting',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Remember that the user rejected this file's output for this task, so the task skips it
     * on later runs until Allow Again. It replaces the file's processed memory for the task.
     *
     * @return Result<int>
     */
    public function recordRejection(string $taskKey, int $mediaFileId, int $jobId): Result
    {
        return $this->recordProcessed($taskKey, $mediaFileId, $jobId, self::REJECTED_STATUS, 'recordRejection');
    }

    /**
     * Write the `task_processed_files` row the staging task's live run would have written at
     * its install, once Accept has installed a replacement.
     *
     * @return Result<int>
     */
    public function recordAccepted(string $taskKey, int $mediaFileId, int $jobId): Result
    {
        return $this->recordProcessed($taskKey, $mediaFileId, $jobId, self::ACCEPTED_STATUS, 'recordAccepted');
    }

    /**
     * Writes nothing when the file row is gone. A staged row finds its original by path and
     * waits through a library purge, and a marker belongs to its file row.
     *
     * @return Result<int>
     */
    private function recordProcessed(string $taskKey, int $mediaFileId, int $jobId, string $status, string $operation): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT INTO task_processed_files (task_key, media_file_id, status, job_id, updated_at)
             SELECT :task, :file, :status, :job, :at FROM media_files WHERE id = :file
             ON CONFLICT (task_key, media_file_id) DO UPDATE
                SET status = excluded.status, job_id = excluded.job_id, updated_at = excluded.updated_at',
            [
                ':task'   => [$taskKey, SQLITE3_TEXT],
                ':file'   => [$mediaFileId, SQLITE3_INTEGER],
                ':status' => [$status, SQLITE3_TEXT],
                ':job'    => [$jobId, SQLITE3_INTEGER],
                ':at'     => [DbClock::now(), SQLITE3_TEXT],
            ],
            $operation,
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * When each file this task skips because it was rejected was rejected, keyed by file id.
     *
     * @return Result<array<int, string>>
     */
    public function rejectionsForTask(string $taskKey): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT media_file_id, updated_at FROM task_processed_files WHERE task_key = :task AND status = :status',
            [':task' => [$taskKey, SQLITE3_TEXT], ':status' => [self::REJECTED_STATUS, SQLITE3_TEXT]],
            'rejectionsForTask',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $rejections = [];
        foreach ($rowsResult->getValue() as $row) {
            $rejections[RowCast::int($row['media_file_id'] ?? null)] = RowCast::string($row['updated_at'] ?? null);
        }

        return Result::successWithArray($rejections, 'Rejections loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Lift a rejection, so the task processes the file again on its next run.
     *
     * @return Result<int> The rejections removed, 0 when there was none.
     */
    public function allowAgain(string $taskKey, int $mediaFileId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM task_processed_files WHERE task_key = :task AND media_file_id = :file AND status = :status',
            [
                ':task'   => [$taskKey, SQLITE3_TEXT],
                ':file'   => [$mediaFileId, SQLITE3_INTEGER],
                ':status' => [self::REJECTED_STATUS, SQLITE3_TEXT],
            ],
            'allowAgain',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * How many of the chosen files this task skips because they were rejected: the files
     * named by id, and the live files under the chosen folders.
     *
     * @param list<int> $mediaFileIds
     * @param list<string> $folders
     * @return Result<int>
     */
    public function countRejections(string $taskKey, array $mediaFileIds, array $folders): Result
    {
        $prefixes = [];
        foreach ($folders as $folder) {
            if (trim($folder) !== '') {
                $prefixes[] = rtrim(PathNormalizer::normalize($folder), '/') . '/';
            }
        }

        $prefixesJson = Json::encodeStored($prefixes);
        if ($prefixesJson === null) {
            return Result::invalidJsonFailure('Could not encode prefixes as JSON: ' . json_last_error_msg());
        }

        $mediaFileIdsJson = Json::encodeValue(array_values($mediaFileIds));
        if ($mediaFileIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(*) FROM task_processed_files tfp
             WHERE tfp.task_key = :task AND tfp.status = :status
               AND (tfp.media_file_id IN (SELECT value FROM json_each(:ids))
                    OR EXISTS (SELECT 1 FROM media_files mf, json_each(:prefixes) p
                               WHERE mf.id = tfp.media_file_id AND mf.deleted_at IS NULL
                                 AND substr(mf.file_path, 1, length(p.value)) = p.value))',
            [
                ':task'     => [$taskKey, SQLITE3_TEXT],
                ':status'   => [self::REJECTED_STATUS, SQLITE3_TEXT],
                ':ids'      => [$mediaFileIdsJson, SQLITE3_TEXT],
                ':prefixes' => [$prefixesJson, SQLITE3_TEXT],
            ],
            'countRejections',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return Result<array<string, true>> */
    public function heldPathKeys(): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, outputs_json FROM staged_outputs',
            [],
            'heldPathKeys',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $keys = [];
        foreach ($rowsResult->getValue() as $row) {
            $files = StagedOutput::filesFromJson(RowCast::string($row['outputs_json'] ?? null), $problem);
            if ($problem !== null) {
                Result::success(StoredJsonProblem::row('staged_outputs', 'outputs_json', RowCast::int($row['id'] ?? null), $problem, 'no held output temps'), LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            }
            foreach ($files as $file) {
                if ($file->role->holdsTemp()) {
                    $keys[PathNormalizer::onDiskKey($file->tempPath)] = true;
                }
            }
        }

        return Result::successWithArray($keys, 'Held output temps loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}

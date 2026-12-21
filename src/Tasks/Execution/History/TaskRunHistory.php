<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TaskFileHistoryPurge;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\TrashCopyRepository;
use App\MediaProcessing\Pipeline\Contracts\DatabaseInterface;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\TrackEdit\TrackPropertyRevert;
use App\Tasks\TrackEdit\TrackRevertRepository;
use Override;

class TaskRunHistory implements DatabaseInterface, TaskFileHistoryPurge
{
    /** The dispositions that mean the file itself changed, so a media_file_events row is written. */
    private const array CHANGE_STATUSES = ['success', 'changed'];

    /** Paths one statement of {@see fetchProcessedAmong()} binds, the size the path lookups of a run's list use. */
    private const int PROCESSED_PATHS_PER_STATEMENT = 500;

    private const string SQL_TASK_FILE_PROCESSED_UPSERT
        = 'INSERT INTO task_processed_files (task_key, media_file_id, status, job_id, updated_at)
         VALUES (:task_key, :media_file_id, :status, :job_id, :updated_at)
         ON CONFLICT(task_key, media_file_id) DO UPDATE SET
             status     = excluded.status,
             job_id     = excluded.job_id,
             updated_at = excluded.updated_at';

    private readonly SqliteConnection $db;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /**
     * Memo for {@see validateTaskJobId()}: job id => whether its jobs row exists.
     *
     * @var array<int, bool>
     */
    private array $validatedJobIds = [];

    public function __construct(
        private readonly LoggerInterface          $logger,
        MainDatabase          $mainDatabase,
        private readonly SqliteRunnerFactory      $sqliteRunnerFactory,
        private readonly MediaFileEventRepository $mediaFileEventRepository,
        private readonly ResultHandler            $resultHandler,
        private readonly JobListedFileRepository    $jobListedFiles,
        private readonly TrashCopyRepository      $trashCopies,
        private readonly TrackRevertRepository    $trackReverts,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Persist one file's disposition. `$json` is the per-file resolution value written to
     * the run's file list and task_processed_files. `$isChange` declares that the item's
     * content changed, so a durable media_file_events row is written even without a new
     * media_file_id, as an in-place content replacement that kept the same path and id does.
     * `$reportJson` is the file's FileReport. `$outputIsProcessed` is the task's
     * {@see \App\Tasks\Contracts\Task::$outputIsProcessed}, which marks the file the change made
     * as processed beside the file it took.
     *
     * `$metadataChanges` are the changes the task made to the records about the file, each of
     * which becomes a `media_file_events` row of its own. When the run made no new file, those rows
     * tell the run's change, so they carry its sentence and its trash copies and the run writes
     * no row of its own beside them, which File History would list as a second line of the same
     * run. A run that made a new file keeps its own row, because that row is the step from the old
     * row to the new one that the file's history and its checksum walk back along.
     *
     * @param list<MetadataChangeFact> $metadataChanges
     * @return Result<int> The file's `job_files` row id, or 0 when it keeps none.
     */
    #[Override]
    public function add(TaskRunFile $taskRunFile, string $json, ?int $outputMediaFileId = null, ?int $inputMediaFileId = null, bool $isChange = false, ?bool $matched = null, ?string $reportJson = null, bool $outputIsProcessed = false, array $metadataChanges = []): Result
    {
        $currentFileId = $taskRunFile->getMediaFileId();

        $mediaFileId = $inputMediaFileId ?? $currentFileId;
        if ($mediaFileId === null) {
            $this->logger->debug('Skipping run history: no media_file_id on item ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
            return Result::noOp('Skipping: no media_file_id.')->withCategory(LogCategory::forClass(self::class));
        }

        $newMediaFileId = null;
        if ($outputMediaFileId !== null && $outputMediaFileId !== $mediaFileId) {
            $newMediaFileId = $outputMediaFileId;
        }

        $json = trim($json) !== '' ? trim($json) : 'completed';

        $taskJobId = $this->resolveTaskJobIdFromEnv();
        $taskJobId = $this->validateTaskJobId($taskJobId);

        $trashFilesRaw = $taskRunFile->getItemDataValue('__trash_files');
        $trashFiles = is_array($trashFilesRaw) ? array_values($trashFilesRaw) : [];

        // The changes to the file's records are written first, so a failure below loses none of
        // the changes the task already made.
        $factsTellTheChange = $metadataChanges !== [] && $newMediaFileId === null;
        if ($metadataChanges !== []) {
            $changedFile = $isChange || $newMediaFileId !== null || in_array(strtolower($json), self::CHANGE_STATUSES, true);
            $this->recordMetadataChanges(
                $mediaFileId,
                $metadataChanges,
                $factsTellTheChange ? $this->dispositionDetails($changedFile ? $trashFiles : [], $reportJson) : [],
            );
        }

        $trackRevertRaw = $taskRunFile->getItemDataValue(TrackPropertyRevert::ITEM_KEY);
        $trackRevertJson = is_array($trackRevertRaw)
            ? (Json::encodeStored($trackRevertRaw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null)
            : null;
        if (is_array($trackRevertRaw) && $trackRevertJson === null) {
            return Result::invalidJsonFailure('Could not encode the track properties for storage.');
        }

        $createdAt = DbClock::now();

        // A file with a per-file log keeps a job_files row, because the log is written to it
        // next and the job log's marker points at its id.
        $jobFileId = 0;
        if ($taskJobId !== null) {
            $fileLog = $taskRunFile->getItemDataValue('__file_log');
            $resolved = $this->jobListedFiles->resolve($taskJobId, new JobFileResult(
                $mediaFileId,
                $json,
                $isChange ? JobFileEffect::Changed : null,
                $matched,
                $reportJson,
                newMediaFileId: $newMediaFileId,
                keepDetail: is_string($fileLog) && trim($fileLog) !== '',
            ));
            if ($resolved->isFailure()) {
                return $resolved;
            }
            $jobFileId = $resolved->getValue();
        }

        $durableResult = $this->recordDurableDisposition($mediaFileId, $newMediaFileId, $taskJobId, $json, $trashFiles, $createdAt, $isChange, $reportJson, $factsTellTheChange);
        if ($durableResult->isFailure()) {
            return $durableResult;
        }
        $durableResult->log($this->resultHandler, __METHOD__);

        // The file a change made has an id of its own, so the mark on the file it took says
        // nothing about it, and the task's next run would take its own output.
        if ($outputIsProcessed && $isChange && $newMediaFileId !== null) {
            $marked = $this->markProcessed($newMediaFileId, $json, $taskJobId, $createdAt);
            if ($marked->isFailure()) {
                return $marked;
            }
        }

        // The records an undo reads go to the main database, which a lost runtime.db keeps.
        if ($taskJobId !== null && $trashFiles !== []) {
            $copies = $this->trashCopies->record($mediaFileId, $taskJobId, $this->currentTaskKey(), $taskRunFile->getRealPath(), $trashFiles, $createdAt);
            if ($copies->isFailure()) {
                return $copies;
            }
        }
        if ($taskJobId !== null && $trackRevertJson !== null && $newMediaFileId !== null) {
            $revert = $this->trackReverts->record($mediaFileId, $newMediaFileId, $taskJobId, $trackRevertJson, $createdAt);
            if ($revert->isFailure()) {
                return $revert;
            }
        }

        return Result::successWithInt($jobFileId);
    }

    /**
     * Batched sibling of {@see add()} for the inconsequential-resolution path in
     * {@see \App\Tasks\Batch\Progress\DeferredResolutionBuffer}, which writes one entry as each
     * file ends. Every entry is a proven no-op,
     * so no entry carries a produced file or a trash copy and none writes a
     * `media_file_events` row.
     *
     * The batch is one transaction, so it costs one fsync and interns each reason once. Every
     * entry resolves its file in the run's list, and a `writeHistory` entry also upserts
     * `task_processed_files`. A batch with a `writeHistory` entry takes `BEGIN IMMEDIATE`,
     * because it writes the main database. Any other batch takes only runtime.db's write lock,
     * so a task that skips most of the library does not hold up a writer of the main database.
     *
     * @param list<array{mediaFileId: int, status: string, writeHistory: bool, matched?: bool|null, report?: string|null, effect?: string|null, keepDetail?: bool}> $entries
     * @return Result<array<int, int|false>> per entry, keyed by its index, the file's
     *         `job_files` row id, 0 when it keeps none, or `false` when nothing was written.
     */
    public function addResolvedBatch(array $entries): Result
    {
        if ($entries === []) {
            return Result::successWithArray([], 'addResolvedBatch: nothing to write.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $taskJobId = $this->validateTaskJobId($this->resolveTaskJobIdFromEnv());
        $taskKey = $this->currentTaskKey();
        $createdAt = DbClock::now();

        /** @var array<int, int|false> $ids */
        $ids = [];

        $runner = $this->sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $run = array_any($entries, static fn(array $entry): bool => $entry['writeHistory'])
            ? $runner->runImmediate(...)
            : static fn(callable $operation, string $context): mixed
                => $runner->runImmediateOn(RuntimeDatabase::SCHEMA_ALIAS, 'job_files', $operation, $context);
        $committed = $run(
            function () use ($entries, $taskJobId, $taskKey, $createdAt, &$ids): bool {
                $tfpStmt = $this->db->prepare(self::SQL_TASK_FILE_PROCESSED_UPSERT);
                if ($tfpStmt === false) {
                    $this->logger->error('addResolvedBatch prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                    return false; // abort → rollback
                }

                $reasons = [];
                foreach ($entries as $i => $entry) {
                    $mediaFileId = $entry['mediaFileId'];
                    $status = trim($entry['status']) !== '' ? trim($entry['status']) : 'completed';
                    $ids[$i] = false;

                    if ($mediaFileId < 1) {
                        continue;
                    }

                    if ($taskJobId !== null) {
                        $written = $this->jobListedFiles->writeResolution($taskJobId, new JobFileResult(
                            $mediaFileId,
                            $status,
                            JobFileEffect::tryFrom($entry['effect'] ?? ''),
                            $entry['matched'] ?? null,
                            $entry['report'] ?? null,
                            keepDetail: ($entry['keepDetail'] ?? false) === true,
                        ), $reasons);
                        if ($written->isFailure()) {
                            $this->logger->warning('addResolvedBatch could not record media_file_id ' . $mediaFileId . ': ' . $written->getMessage(), LogCategory::forClass(self::class));
                            continue;
                        }
                        $ids[$i] = $written->getValue();
                    }

                    if ($entry['writeHistory'] !== true) {
                        continue;
                    }

                    // Upsert task_processed_files, the durable --skip-processed memory.
                    $tfpStmt->reset();
                    $tfpStmt->clear();
                    $tfpStmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
                    $tfpStmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
                    $tfpStmt->bindValue(':status', $status, SQLITE3_TEXT);
                    $tfpStmt->bindValue(':job_id', $taskJobId, $taskJobId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                    $tfpStmt->bindValue(':updated_at', $createdAt, SQLITE3_TEXT);
                    if ($tfpStmt->execute() === false) {
                        $this->logger->warning('addResolvedBatch task_processed_files upsert failed for media_file_id ' . $mediaFileId . ': ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                    }
                }

                return true; // commit
            },
            'addResolvedBatch',
        );

        if ($committed === false) {
            return Result::databaseFailure('addResolvedBatch transaction failed: ' . CountFormatter::withNoun(count($entries), 'resolution', 'resolutions') . ' not persisted.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($ids, 'addResolvedBatch persisted ' . CountFormatter::withNoun(count($entries), 'resolution', 'resolutions') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Write one durable `media_file_events` row per metadata change a task performed, the
     * evidence of accepted changes, including changes before a failure.
     *
     * It is separate from {@see recordDurableDisposition()} because the cardinalities
     * differ: a disposition is one row per file, and a metadata change is one row per
     * change, so two tags added to one title are two rows, each readable on its own in the
     * file-history modal.
     *
     * `$runDetails` are the details of the run's own row when these rows stand in for it, as
     * {@see add()} says: the run's sentence goes on every row, because File History reads each
     * row's line from it once the run's own rows are pruned, and the trash copies go on the first
     * row alone, because each copy is one file.
     *
     * Best-effort, like every other companion write here: a failed event write is logged and
     * never interrupts the run.
     *
     * @param list<MetadataChangeFact> $facts
     * @param array{summary?: string, trash_files?: list<mixed>} $runDetails
     */
    public function recordMetadataChanges(int $mediaFileId, array $facts, array $runDetails = []): void
    {
        if ($facts === [] || $mediaFileId < 1) {
            return;
        }

        $taskKey = $this->currentTaskKey();
        $taskJobId = $this->validateTaskJobId($this->resolveTaskJobIdFromEnv());

        foreach (array_values($facts) as $i => $fact) {
            $detailsJson = Json::encodeStored(
                [
                    'detail' => $fact->detail,
                    ...($fact->path !== '' ? ['path' => $fact->path] : []),
                    ...($fact->written !== null ? ['written' => $fact->written->toStored()] : []),
                    ...(isset($runDetails['summary']) ? ['summary' => $runDetails['summary']] : []),
                    ...($i === 0 && ($runDetails['trash_files'] ?? []) !== [] ? ['trash_files' => $runDetails['trash_files']] : []),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
            if ($detailsJson === null) {
                Result::invalidJsonFailure('Could not encode metadata change details for storage.')->log($this->resultHandler, __METHOD__);
                continue;
            }

            $this->mediaFileEventRepository->record(
                $mediaFileId,
                null,
                $taskJobId,
                $taskKey,
                $fact->kind->value,
                $detailsJson,
            )->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Writes the durable event of a split on its original, naming the files the split made and
     * the original's subtitle files it sent to the trash, so a Restore of the original moves the
     * parts and their subtitles to the trash and brings the subtitles back after the run's own rows
     * are pruned. The event names no new file, because no one file replaced the original.
     *
     * Best-effort, like every other companion write here: a failed event write is logged and
     * never interrupts the run.
     *
     * @param list<int> $partIds
     * @param list<int> $subtitleIds the original's subtitle files that went to the trash with it
     * @param list<int> $subtitlePartIds the subtitle files the split cut for the parts
     */
    public function recordSplit(int $originalId, array $partIds, string $summary, array $subtitleIds = [], array $subtitlePartIds = []): void
    {
        if ($originalId < 1 || $partIds === []) {
            return;
        }
        $details = ['parts' => array_values($partIds)];
        if ($subtitleIds !== []) {
            $details['subtitles'] = array_values($subtitleIds);
        }
        if ($subtitlePartIds !== []) {
            $details['subtitle_parts'] = array_values($subtitlePartIds);
        }
        if (trim($summary) !== '') {
            $details['summary'] = $summary;
        }
        $detailsJson = Json::encodeStored($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($detailsJson === null) {
            Result::invalidJsonFailure('Could not encode the split event details for storage.')->log($this->resultHandler, __METHOD__);
            return;
        }

        $this->mediaFileEventRepository->record(
            $originalId,
            null,
            $this->validateTaskJobId($this->resolveTaskJobIdFromEnv()),
            $this->currentTaskKey(),
            MediaFileEventRepository::KIND_SPLIT,
            $detailsJson,
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Writes the durable event that says this run placed the file itself, so a task that follows
     * within the hot window reads it as Tabularr's own finished write rather than as a file
     * another program may still be writing. The probe still compares the size and time the row
     * records with the file, so a file someone writes to afterwards is no longer covered.
     *
     * `$madeFromMediaFileId` names the file of the run the new file was made from, such as the
     * video an audio track was extracted from, which the event keeps as `made_from` in its
     * details, so the task monitor's row for that file offers the new file for preview.
     *
     * Best-effort, like every other companion write here.
     */
    public function recordPlaced(int $mediaFileId, ?int $madeFromMediaFileId = null): void
    {
        if ($mediaFileId < 1) {
            return;
        }

        $this->mediaFileEventRepository->record(
            $mediaFileId,
            $mediaFileId,
            $this->validateTaskJobId($this->resolveTaskJobIdFromEnv()),
            $this->currentTaskKey(),
            MediaFileEventRepository::KIND_ADDED,
            $madeFromMediaFileId !== null && $madeFromMediaFileId > 0 ? Json::encodeValue([MediaFileEventRepository::MADE_FROM => $madeFromMediaFileId]) : null,
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Best-effort companion writes for a file disposition, stored in the main database so
     * they survive pruning of the per-run history in runtime.db:
     *
     *  - task_processed_files holds the latest disposition per task and file, and feeds
     *    --skip-processed through {@see wasProcessedBefore()};
     *  - media_file_events is the durable change log, written only for a disposition that
     *    changed the file, whether by producing a new file or by mutating it in place. Its
     *    details carry the copies the run kept in the trash and the report's one sentence,
     *    so file history can say what the task did after the run's own rows are pruned.
     *
     * A processed-file write failure returns to the caller, which logs it without interrupting the task run.
     * `$factsTellTheChange` says the rows of the run's metadata changes stand in for its own row,
     * as {@see add()} says, so it writes none.
     *
     * @param list<mixed> $trashFiles
     * @return Result<null>
     */
    private function recordDurableDisposition(
        int     $mediaFileId,
        ?int    $newMediaFileId,
        ?int    $taskJobId,
        string  $status,
        array   $trashFiles,
        string  $now,
        bool    $isChange = false,
        ?string $reportJson = null,
        bool    $factsTellTheChange = false,
    ): Result {
        $details = $this->dispositionDetails($trashFiles, $reportJson);

        $taskKey = $this->currentTaskKey();

        $marked = $this->markProcessed($mediaFileId, $status, $taskJobId, $now);
        if ($marked->isFailure()) {
            return $marked;
        }

        $isChange = $isChange || $newMediaFileId !== null || in_array(strtolower($status), self::CHANGE_STATUSES, true);
        if (!$isChange || $factsTellTheChange) {
            return Result::success();
        }

        $detailsJson = null;
        if ($details !== []) {
            $detailsJson = Json::encodeStored($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($detailsJson === null) {
                return Result::invalidJsonFailure('Could not encode file event details for storage.');
            }
        }

        // Best-effort: a failed event write is logged but never interrupts the task.
        $this->mediaFileEventRepository->record(
            $mediaFileId,
            $newMediaFileId,
            $taskJobId,
            $taskKey,
            $status,
            $detailsJson,
        )->log($this->resultHandler, __METHOD__);

        return Result::success();
    }

    /**
     * The details a run's change event keeps: the copies the run kept in the trash and the
     * report's one sentence, so file history can say what the task did after the run's own rows
     * are pruned.
     *
     * @param list<mixed> $trashFiles
     * @return array{summary?: string, trash_files?: list<mixed>}
     */
    private function dispositionDetails(array $trashFiles, ?string $reportJson): array
    {
        $details = [];
        if ($trashFiles !== []) {
            $details['trash_files'] = $trashFiles;
        }
        $report = FileReport::fromJson($reportJson, $reportProblem);
        if ($report !== null && $reportProblem === null && trim($report->summary) !== '') {
            $details['summary'] = $report->summary;
        }

        return $details;
    }

    /**
     * Writes the file's latest disposition for the running task to task_processed_files,
     * which is what Skip Processed Files reads.
     *
     * @return Result<null>
     */
    private function markProcessed(int $mediaFileId, string $status, ?int $taskJobId, string $now): Result
    {
        $stmt = $this->db->prepare(self::SQL_TASK_FILE_PROCESSED_UPSERT);
        if ($stmt === false) {
            return Result::databaseFailure('task_processed_files upsert prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':task_key', $this->currentTaskKey(), SQLITE3_TEXT);
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->bindValue(':job_id', $taskJobId, $taskJobId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        if (!$this->executeWriteWithRetry($stmt, 'upsert task_processed_files')) {
            return Result::databaseFailure('task_processed_files upsert execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    #[Override]
    public function exists(TaskRunFile $taskRunFile): Result
    {
        $mediaFileId = $taskRunFile->getMediaFileId();
        if ($mediaFileId === null) {
            return Result::successWithBool(false);
        }

        // A file is listed by its own id, and a produced file is named only on its source's
        // job_files row. The literal `media_file_id > 0` lets the planner seek the list index.
        return $this->sqliteStatementRunner->exists(
            'SELECT 1 WHERE EXISTS (
                 SELECT 1 FROM "runtime"."job_listed_files" l
                 JOIN "jobs" j ON j.id = l.job_id AND j.task_key = :task_key
                 WHERE l.media_file_id = :media_file_id AND l.media_file_id > 0
             ) OR EXISTS (
                 SELECT 1 FROM "runtime"."job_files" jf
                 JOIN "jobs" j ON j.id = jf.job_id AND j.task_key = :task_key
                 WHERE jf.new_media_file_id = :media_file_id
             )',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER], ':task_key' => [$this->currentTaskKey(), SQLITE3_TEXT]],
            'exists',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether this file already reached a resolved disposition for this task.
     *
     * It reads the compact task_processed_files table in the main database rather than the
     * prunable per-run history, so --skip-processed keeps its memory however aggressively
     * runtime.db is pruned. A 'failed' resolution does not count as processed, because the
     * user likely wants to retry those files. A skip is never persisted here, because it is
     * re-evaluated, so only an 'evaluated' resolution marks a file processed. A rejection is
     * not processed either: the rejection skip gives that file its own reason.
     *
     * @return Result<bool>
     */
    public function wasProcessedBefore(int $mediaFileId, string $taskKey): Result
    {
        return $this->sqliteStatementRunner->exists(
            "SELECT 1 FROM task_processed_files
             WHERE media_file_id = :media_file_id
               AND task_key = :task_key
               AND status NOT IN ('queued', 'failed', :rejected)",
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER], ':task_key' => [$taskKey, SQLITE3_TEXT], ':rejected' => [StagedOutputRepository::REJECTED_STATUS, SQLITE3_TEXT]],
            'wasProcessedBefore',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The live library file at each of `$paths`, with whether this task processed it, for a
     * Skip Processed run that decides a chunk of its own listed files at a time. A run reads
     * only its own files this way, never the task's whole processed memory, which holds every
     * file the task ever processed in every library and grew past the worker's memory limit on
     * a second run over a large library. A path with no live library file is left out. It uses
     * the predicate of {@see wasProcessedBefore()}, so a 'queued', 'failed', or rejected
     * resolution does not count as processed.
     *
     * @param list<string> $paths
     * @return Result<array<string, array{0: int, 1: bool}>> each path's library ID and whether it was processed
     */
    public function fetchProcessedAmong(string $taskKey, array $paths): Result
    {
        $rows = [];
        foreach (array_chunk(array_values(array_unique($paths)), self::PROCESSED_PATHS_PER_STATEMENT) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_TEXT);
            $fetched = $this->sqliteStatementRunner->fetchAll(
                "SELECT /* bulk-read-allow: one row for each of the at most 500 paths the statement names, since a path has one live file */ mf.file_path AS file_path, mf.id AS media_file_id, tfp.media_file_id IS NOT NULL AS processed
                 FROM media_files mf
                 LEFT JOIN task_processed_files tfp
                   ON tfp.task_key = :task_key AND tfp.media_file_id = mf.id
                  AND tfp.status NOT IN ('queued', 'failed', :rejected)
                 WHERE mf.file_path IN (" . $in->sql . ') AND mf.deleted_at IS NULL',
                [':task_key' => [$taskKey, SQLITE3_TEXT], ':rejected' => [StagedOutputRepository::REJECTED_STATUS, SQLITE3_TEXT]] + $in->bindings,
                'fetchProcessedAmong',
                LogCategory::forClass(self::class),
            );
            if ($fetched->isFailure()) {
                return $fetched;
            }
            foreach ($fetched->getValue() as $row) {
                $path = RowCast::string($row['file_path'] ?? '');
                $mediaFileId = RowCast::int($row['media_file_id'] ?? 0);
                if ($path !== '' && $mediaFileId >= 1) {
                    $rows[$path] = [$mediaFileId, RowCast::int($row['processed'] ?? 0) === 1];
                }
            }
        }

        return Result::successWithArray($rows, 'processed memory of ' . CountFormatter::withNoun(count($rows), 'listed file', 'listed files') . ' read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The file's place in its latest run, with the run's job id, its list position, its state
     * and its `job_files` row id, or an empty array when no run lists it. A produced file
     * finds the run of the file it came from.
     *
     * @return Result<array<string, mixed>>
     */
    public function getHistory(TaskRunFile $taskRunFile): Result
    {
        $mediaFileId = $taskRunFile->getMediaFileId();
        if ($mediaFileId === null) {
            return Result::successWithArray([], 'No media_file_id.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT job_id, seq, media_file_id, state, job_file_id FROM "runtime"."job_listed_files"
             WHERE media_file_id = :media_file_id AND media_file_id > 0
             UNION ALL
             SELECT l.job_id, l.seq, l.media_file_id, l.state, l.job_file_id
             FROM "runtime"."job_files" jf
             JOIN "runtime"."job_listed_files" l ON l.job_file_id = jf.id AND l.job_id = jf.job_id
             WHERE jf.new_media_file_id = :media_file_id
             ORDER BY job_id DESC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'getHistory',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        return Result::successWithArray($row ?? [], 'History row loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Sets the status of the file in its latest run. The list takes the state the word names,
     * and the file's `job_files` row, when it has one, takes the word.
     *
     * @param array<string, mixed> $data
     */
    #[Override]
    public function update(TaskRunFile $taskRunFile, array $data): Result
    {
        $history = $this->getHistory($taskRunFile);
        if ($history->isFailure() || $history->getValue() === null || $history->getValue() === []) {
            return Result::noOp('No history row to update.')->withCategory(LogCategory::forClass(self::class));
        }
        if (!isset($data['status'])) {
            return Result::noOp('No updates to apply.')->withCategory(LogCategory::forClass(self::class));
        }

        $row = $history->getValue();
        $status = Cast::toString($data['status']);
        $listed = $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."job_listed_files" SET state = :state WHERE job_id = :job_id AND seq = :seq',
            [
                ':state'  => [JobFileState::fromResult($status, null, null)->value, SQLITE3_INTEGER],
                ':job_id' => [RowCast::int($row['job_id'] ?? 0), SQLITE3_INTEGER],
                ':seq'    => [RowCast::int($row['seq'] ?? 0), SQLITE3_INTEGER],
            ],
            'update list',
            LogCategory::forClass(self::class),
        );
        if ($listed->isFailure()) {
            return $this->failedAt('update list', $listed);
        }

        $detail = $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."job_files" SET status = :status WHERE id = :id',
            [':status' => [$status, SQLITE3_TEXT], ':id' => [RowCast::int($row['job_file_id'] ?? 0), SQLITE3_INTEGER]],
            'update detail',
            LogCategory::forClass(self::class),
        );

        return $detail->isFailure() ? $this->failedAt('update detail', $detail) : Result::success();
    }

    /**
     * Removes the file from every run of the current task, together with the `job_files`
     * rows that name it as their source or their product.
     */
    #[Override]
    public function delete(TaskRunFile $taskRunFile): Result
    {
        $mediaFileId = $taskRunFile->getMediaFileId();
        if ($mediaFileId === null) {
            return Result::noOp('No media_file_id to delete.')->withCategory(LogCategory::forClass(self::class));
        }

        $bindings = [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER], ':task_key' => [$this->currentTaskKey(), SQLITE3_TEXT]];
        $statements = [
            'delete list rows' => 'DELETE FROM "runtime"."job_listed_files"
                WHERE media_file_id = :media_file_id AND media_file_id > 0
                  AND job_id IN (SELECT id FROM "jobs" WHERE task_key = :task_key)',
            'unlink produced rows' => 'UPDATE "runtime"."job_listed_files" SET job_file_id = NULL
                WHERE job_file_id IN (
                    SELECT jf.id FROM "runtime"."job_files" jf
                    JOIN "jobs" j ON j.id = jf.job_id AND j.task_key = :task_key
                    WHERE jf.new_media_file_id = :media_file_id
                )',
            'delete detail rows' => 'DELETE FROM "runtime"."job_files"
                WHERE (media_file_id = :media_file_id OR new_media_file_id = :media_file_id)
                  AND job_id IN (SELECT id FROM "jobs" WHERE task_key = :task_key)',
        ];
        foreach ($statements as $context => $sql) {
            $deleted = $this->sqliteStatementRunner->execute($sql, $bindings, $context, LogCategory::forClass(self::class));
            if ($deleted->isFailure()) {
                return $this->failedAt($context, $deleted);
            }
        }

        return Result::success();
    }

    /**
     * Hard-delete the task_processed_files rows for the given file ids. Purge uses it,
     * because a purged file's --skip-processed memory would otherwise make a future re-scan
     * skip re-processing it.
     *
     * An empty array is a no-op success returning 0.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>  Rows-affected count.
     */
    #[Override]
    public function deleteLastRunByMediaFileIds(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithInt(0);
        }

        $total = 0;
        foreach (array_chunk($mediaFileIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));
            $stmt = $this->db->prepare("DELETE FROM task_processed_files WHERE media_file_id IN ({$run->sql})");
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteLastRunByMediaFileIds prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if (!$this->executeWriteWithRetry($stmt, 'deleteLastRunByMediaFileIds')) {
                return Result::databaseFailure('deleteLastRunByMediaFileIds execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $total += $this->db->changes();
        }

        if ($total > 0) {
            $this->logger->debug('Deleted ' . CountFormatter::withNoun($total, 'task_processed_files row', 'task_processed_files rows') . ' for purged files.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }

    /**
     * Hard-delete the runtime.job_files rows, which hold the per-run bulk data, referencing
     * any of the given file ids as source or replacement, and the track edit records that name
     * them. Purge uses it: the job metadata in
     * the jobs row is kept as history, while the per-file rows are orphaned once media_files
     * is gone, so they are cleaned up here rather than left to the age-based
     * TaskHistoryPruner, which prunes by job age rather than by file identity and would not
     * target the purged files.
     *
     * job_logs and job_data_groups are per job rather than per file and are left untouched,
     * because they remain valid history for the job after some of its files are purged.
     *
     * An empty array is a no-op success returning 0.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>  Rows-affected count.
     */
    #[Override]
    public function deleteJobFilesByMediaFileIds(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithInt(0);
        }

        // A track edit's record goes with either file it names, because a purged version has
        // nothing to write back to. The trash copies stay, since they point at no row.
        $reverts = $this->trackReverts->deleteForFiles(array_values($mediaFileIds));
        if ($reverts->isFailure()) {
            return $this->failedAt('deleteJobFilesByMediaFileIds track reverts', $reverts);
        }
        $total = $reverts->getValue();
        foreach (array_chunk(array_values($mediaFileIds), 500) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            // A file that produced a purged file keeps its place in the run, so its list row
            // only loses the link before the `job_files` row goes.
            $listed = $this->sqliteStatementRunner->execute(
                "DELETE FROM \"runtime\".\"job_listed_files\" WHERE media_file_id IN ({$in->sql}) AND media_file_id > 0",
                $in->bindings,
                'deleteJobFilesByMediaFileIds list',
                LogCategory::forClass(self::class),
            );
            if ($listed->isFailure()) {
                return $this->failedAt('deleteJobFilesByMediaFileIds list', $listed);
            }
            $unlinked = $this->sqliteStatementRunner->execute(
                "UPDATE \"runtime\".\"job_listed_files\" SET job_file_id = NULL
                 WHERE job_file_id IN (SELECT id FROM \"runtime\".\"job_files\" WHERE new_media_file_id IN ({$in->sql}))",
                $in->bindings,
                'deleteJobFilesByMediaFileIds unlink',
                LogCategory::forClass(self::class),
            );
            if ($unlinked->isFailure()) {
                return $this->failedAt('deleteJobFilesByMediaFileIds unlink', $unlinked);
            }
            $details = $this->sqliteStatementRunner->execute(
                "DELETE FROM \"runtime\".\"job_files\"
                 WHERE (media_file_id IN ({$in->sql}) AND media_file_id > 0) OR new_media_file_id IN ({$in->sql})",
                $in->bindings,
                'deleteJobFilesByMediaFileIds detail',
                LogCategory::forClass(self::class),
            );
            if ($details->isFailure()) {
                return $this->failedAt('deleteJobFilesByMediaFileIds detail', $details);
            }
            $total += $listed->getValue() + $details->getValue();
        }

        if ($total > 0) {
            $this->logger->debug('Deleted ' . CountFormatter::withNoun($total, 'run file row', 'run file rows') . ' for purged files.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }

    /**
     * Drops the run rows of files whose media_files row is gone. A file listed by its path has
     * no media_files id yet and stays.
     */
    #[Override]
    public function optimize(): Result
    {
        $statements = [
            'optimize list' => 'DELETE FROM "runtime"."job_listed_files"
                WHERE media_file_id > 0 AND media_file_id NOT IN (SELECT id FROM media_files)',
            'optimize detail' => 'DELETE FROM "runtime"."job_files"
                WHERE media_file_id > 0 AND media_file_id NOT IN (SELECT id FROM media_files)',
        ];
        foreach ($statements as $context => $sql) {
            $deleted = $this->sqliteStatementRunner->execute($sql, [], $context, LogCategory::forClass(self::class));
            if ($deleted->isFailure()) {
                return $this->failedAt($context, $deleted);
            }
        }

        return Result::success();
    }

    /**
     * A failed statement named by the step that ran it, carrying the statement's own message.
     *
     * @param Result<mixed> $failure
     * @return Result<never>
     */
    private function failedAt(string $context, Result $failure): Result
    {
        return Result::databaseFailure($context . ' failed: ' . $failure->getMessage())->withCategory(LogCategory::forClass(self::class));
    }

    private function executeWriteWithRetry(SqliteStatement $stmt, string $context): bool
    {
        $result = $this->sqliteStatementRunner->executeWrite($stmt, 'TaskRunHistory ' . $context);

        return $result !== false;
    }

    private function resolveTaskJobIdFromEnv(): ?int
    {
        $raw = getenv('TASK_JOB_ID');
        if ($raw === false || trim((string) $raw) === '') {
            return null;
        }

        $jobId = (int) $raw;
        return $jobId > 0 ? $jobId : null;
    }

    /**
     * The key of the task whose job is executing, resolved at call time, or an empty string.
     *
     * The task worker and `bin/run.php` set TASK_ID to the key around each run, and a lane
     * child inherits it, so the live environment variable is the accurate per-job source.
     * The boot-time script name cannot be, because one worker runs a chain of tasks.
     *
     * @phpstan-impure
     */
    public function currentTaskKey(): string
    {
        $raw = getenv('TASK_ID');

        return $raw === false ? '' : trim((string) $raw);
    }

    /**
     * Verify that a job_id exists in the jobs table of the main database. It returns null
     * when it does not, discarding the invalid reference.
     */
    private function validateTaskJobId(?int $taskJobId): ?int
    {
        if ($taskJobId === null || $taskJobId <= 0) {
            return null;
        }

        // Memoized per id. A jobs row, once seen, does not disappear mid-run, and this is
        // called once per deferred-resolution flush, so without the memo a large run
        // re-verifies the same id hundreds of times. It is keyed by id rather than held in
        // a single slot, because a worker process chains jobs.
        if (isset($this->validatedJobIds[$taskJobId])) {
            return $this->validatedJobIds[$taskJobId] ? $taskJobId : null;
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 FROM "jobs" WHERE id = :id',
            [':id' => [$taskJobId, SQLITE3_INTEGER]],
            'validateTaskJobId',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return null; // a transient failure, which is not memoized
        }

        $exists = $fetchResult->getValue() !== null;
        $this->validatedJobIds[$taskJobId] = $exists;

        return $exists ? $taskJobId : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Streaming\HlsSessionStopper;
use App\Streaming\HlsSubject;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Manage\AcceptStagedOutput;

/**
 * What Accept, Reject and Allow Again do, for the Staged Files page and the task monitor.
 *
 * Accept only enqueues: one Accept Staged Output run per staging run, carrying that run's choice to
 * ask connections to rescan, so a large Accept all shows up as runs with their own monitors.
 * Reject deletes the outputs at once, through the trash when one is set, and never touches
 * the original, except that a join or a split whose run stopped while it installed first gets
 * every move put back, through {@see JoinedInstallUndo} and {@see SplitInstallUndo}, so the
 * outputs wait in `.tmp/` again and the folder holds the original and its files as it did before.
 * A rejected output in the trash keeps a snapshot of its row and a
 * `task_trash_copies` row per file, so {@see StagedOutputReturner} can bring it back.
 *
 * Both end the Staged Files player's conversions of the outputs they decide first, because
 * Accept moves the outputs and Reject deletes them, and a conversion must not outlive its
 * output or hold it open while it moves.
 */
class StagedOutputDecisions
{
    private const string CATEGORY = self::class;

    /** The staging run's options an Accept run carries, because the install acts on them. */
    private const array CARRIED_OPTIONS = ['ask_connections_to_rescan'];

    public function __construct(
        private readonly StagedOutputRepository     $stagedOutputs,
        private readonly TaskHandler                $taskHandler,
        private readonly TaskJobRepository          $jobs,
        private readonly JobSettingsRepository      $jobSettings,
        private readonly TaskJobLifecycleRepository $jobLifecycle,
        private readonly StagedOutputNotifier       $notifier,
        private readonly FileTransfer               $fileTransfer,
        private readonly TrashPathProvider          $trashPaths,
        private readonly OutputTempPathProvider     $outputTemps,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly TaskRegistry $taskRegistry,
        private readonly TrashCopyRepository        $trashCopies,
        private readonly HlsSessionStopper          $playback,
        private readonly JoinedInstallUndo          $joinUndo,
        private readonly SplitInstallUndo           $splitUndo,
    ) {}

    /**
     * Enqueue the install of these staged outputs, one run per staging run.
     *
     * @param list<int> $stagedIds
     * @return Result<list<int>> The job ids of the runs it started.
     */
    public function accept(array $stagedIds): Result
    {
        $rowsResult = $this->stagedOutputs->findMany($stagedIds)->log($this->resultHandler, __METHOD__);
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }
        $rows = $rowsResult->getValue();
        if ($rows === []) {
            return Result::noOp('These outputs were already accepted or rejected.', LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        // A row an earlier Accept already covers is left to that run, so no file is
        // installed twice.
        $beingAcceptedResult = $this->stagedOutputs->idsBeingAccepted()->log($this->resultHandler, __METHOD__);
        if ($beingAcceptedResult->isFailure()) {
            return $beingAcceptedResult;
        }
        $beingAccepted = $beingAcceptedResult->getValue();
        $rows = array_values(array_filter($rows, static fn(StagedOutput $row): bool => !isset($beingAccepted[$row->id])));
        if ($rows === []) {
            return Result::noOp('These outputs are already being accepted.', LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $this->playback->stopSubjects(array_merge(...array_map(self::playbackKeys(...), $rows)));

        $byJob = [];
        foreach ($rows as $row) {
            $byJob[$row->jobId][] = $row;
        }

        $jobIds = [];
        foreach ($byJob as $stagingJobId => $jobRows) {
            $launch = $this->taskHandler->launch([
                'task_key'        => $this->taskRegistry->keyFor(AcceptStagedOutput::class),
                'plan'           => [
                    'version'        => 1,
                    'staging_job_id' => $stagingJobId,
                    'entries'        => array_map(static fn(StagedOutput $row): array => [
                        'media_file_id' => $row->mediaFileId,
                        'path'          => $row->sourcePath,
                        'staged_id'     => $row->id,
                    ], $jobRows),
                ],
                'options'        => $this->carriedOptions($stagingJobId),
                'trigger_source' => 'manual',
            ])->log($this->resultHandler, __METHOD__);
            if ($launch->isFailureOrNoOp()) {
                return $jobIds === []
                    ? $launch
                    : Result::logicFailure(sprintf(
                        'Started %d of %s accept runs, then: %s',
                        count($jobIds),
                        CountFormatter::format(count($byJob)),
                        ReaderMessage::of($launch),
                    ))->withCause($launch)->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $payload = $launch->getValue();
            $jobIds[] = Cast::toInt(is_array($payload) ? ($payload['job_id'] ?? 0) : 0);
        }

        return Result::successWithArray($jobIds, sprintf('Accepting %s.', CountFormatter::withNoun(count($rows), 'staged output', 'staged outputs')))
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Delete these staged outputs and keep the originals as they are. With `$skipOnLaterRuns`
     * the task that staged each one also skips its original from now on, until Allow Again.
     *
     * A row whose outputs could not all be deleted stays, so it can be rejected again.
     * With `$toTrashOnly`, which the page sends when it said the outputs go to the trash, a
     * row whose trash is not available now stays too, and nothing of it is deleted. With
     * `$replaced`, which a run that replaces the outputs sends, the staging run's row says the
     * output was replaced rather than rejected, and no move is put back, because the row never
     * installed and a run that installed at once in its place made the moves its paths show.
     *
     * @param list<int> $stagedIds
     * @return Result<int> How many were rejected.
     */
    public function reject(array $stagedIds, bool $skipOnLaterRuns, bool $toTrashOnly = false, bool $replaced = false): Result
    {
        $rowsResult = $this->stagedOutputs->findMany($stagedIds)->log($this->resultHandler, __METHOD__);
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $beingAcceptedResult = $this->stagedOutputs->idsBeingAccepted()->log($this->resultHandler, __METHOD__);
        if ($beingAcceptedResult->isFailure()) {
            return $beingAcceptedResult;
        }
        $beingAccepted = $beingAcceptedResult->getValue();

        $rejected = 0;
        /** @var list<int> $rejectedIds */
        $rejectedIds = [];
        $failures = [];
        foreach ($rowsResult->getValue() as $row) {
            // An Accept run may already be moving this row's files, and deleting them under
            // it would leave a split half installed.
            if (isset($beingAccepted[$row->id])) {
                $failures[] = basename($row->sourcePath) . ' is already being accepted.';
                continue;
            }

            $this->playback->stopSubjects(self::playbackKeys($row));
            // A join or a split whose run stopped while it installed gets every move put back first,
            // so its outputs are back in .tmp/ and the row's original is in its folder again. A row
            // a later run replaced never installed, and the moves its paths show are that run's.
            $left = $replaced ? [] : [...$this->joinUndo->undo($row->files), ...$this->splitUndo->undo($row)];
            if ($left !== []) {
                $failures[] = basename($row->sourcePath) . ': ' . implode(' ', $left);
                continue;
            }
            $this->removePartMadeTrashCopies($row);
            $kept = $this->stagedOutputs->keepRejectedOutput($row)->log($this->resultHandler, __METHOD__);
            if ($kept->isFailure()) {
                $failures[] = basename($row->sourcePath) . ': ' . ReaderMessage::of($kept);
                continue;
            }

            $deleted = $this->deleteOutputs($row, $toTrashOnly)->log($this->resultHandler, __METHOD__);
            $this->stagedOutputs->dropRejectedOutputWithoutCopies($row->jobId, $row->mediaFileId)->log($this->resultHandler, __METHOD__);
            if ($deleted->isFailure()) {
                $failures[] = ReaderMessage::of($deleted);
                continue;
            }

            $this->stagedOutputs->delete($row->id)->log($this->resultHandler, __METHOD__);
            if ($skipOnLaterRuns) {
                $this->stagedOutputs->recordRejection($row->taskKey, $row->mediaFileId, $row->jobId)
                    ->log($this->resultHandler, __METHOD__);
            }
            $this->jobLifecycle->updateJobFileStatus(
                $row->jobId,
                $row->mediaFileId,
                'evaluated',
                null,
                JobFileEffect::Rejected,
                StagedDecisionReport::rejected($row->report, $replaced)->toJson(),
            )->log($this->resultHandler, __METHOD__);
            if ($skipOnLaterRuns) {
                // Each run that rejected the file says it is skipped and offers Allow Again again.
                $this->notifier->skipChanged($row->taskKey, $row->mediaFileId);
            }
            $this->logger->info('Rejected the staged output of ' . LogText::path($row->sourcePath), LogCategory::forClass(self::CATEGORY));
            $rejectedIds[] = $row->id;
            $rejected++;
        }

        if ($rejected > 0) {
            $this->notifier->changed($rejectedIds);
        }

        if ($failures !== []) {
            return Result::fileSystemFailure(sprintf(
                NameMark::fromStars('Rejected %s of %s. The rest stay in *Staged Files*: %s'),
                CountFormatter::format($rejected),
                CountFormatter::format($rejected + count($failures)),
                implode(' ', $failures),
            ))->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::successWithInt($rejected, sprintf('Rejected %s.', CountFormatter::withNoun($rejected, 'staged output', 'staged outputs')), $rejected > 0 ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Removes the part-made copies that a run left in the `.tmp` folder of the trash when it was
     * ended while it copied a file of this row to a trash on another disk. The files are back in
     * their folder now, so no later move of them would remove the copies, and the daily sweep
     * takes one only once it is a day old.
     */
    private function removePartMadeTrashCopies(StagedOutput $row): void
    {
        foreach ($row->files as $file) {
            if (!$file->role->holdsTemp() && $file->finalPath !== '') {
                $this->fileTransfer->removeAbandonedCopies($file->tempPath, $file->finalPath);
            }
        }
    }

    /**
     * The keys that name the player's conversions of a row's outputs. The archive entry is the
     * original, which plays through its own library row, so it has none.
     *
     * @return list<string>
     */
    private static function playbackKeys(StagedOutput $row): array
    {
        $keys = [];
        foreach ($row->files as $index => $file) {
            if ($file->role->holdsTemp()) {
                $keys[] = HlsSubject::stagedOutputKey($row->id, $index);
            }
        }

        return $keys;
    }

    /**
     * Lift the rejection of this run's file, so its task processes the file again, and tell the
     * open monitors of the runs that rejected it, whose rows then no longer offer Allow Again.
     *
     * @return Result<int> The rejections lifted, 0 when there was none.
     */
    public function allowAgain(int $jobId, int $mediaFileId): Result
    {
        $jobResult = $this->jobs->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return $jobResult;
        }

        $taskKey = $jobResult->getValue()->taskKey;
        $lifted = $this->stagedOutputs->allowAgain($taskKey, $mediaFileId);
        if ($lifted->isSuccess() && $lifted->getValue() > 0) {
            $this->notifier->skipChanged($taskKey, $mediaFileId);
        }

        return $lifted;
    }

    /**
     * The carried options as the staging run had them: its own value when it set one, else
     * the default it recorded. A key it has neither for is left to the Accept run's default.
     *
     * @return array<string, mixed>
     */
    private function carriedOptions(int $stagingJobId): array
    {
        $jobResult = $this->jobs->getById($stagingJobId)->log($this->resultHandler, __METHOD__);
        $runValues = $jobResult->isSuccess() ? $jobResult->getValue()->options : [];
        $recordedResult = $this->jobSettings->forJob($stagingJobId)->log($this->resultHandler, __METHOD__);
        $recorded = $recordedResult->isSuccess() ? $recordedResult->getValue() : [];

        $options = [];
        foreach (self::CARRIED_OPTIONS as $key) {
            if (array_key_exists($key, $runValues)) {
                $options[$key] = Cast::toBool($runValues[$key]);
            } elseif (isset($recorded[$key])) {
                $options[$key] = Cast::toBool($recorded[$key]['value']);
            }
        }

        return $options;
    }

    /**
     * Delete a row's outputs: into the trash when one is set, as the app removes any file,
     * and otherwise from disk. The archive entry names the original and is never touched.
     *
     * Every output is checked before any is removed. The path comes from the stored row, so
     * a file that is not directly inside a hidden temp directory, by its stored and its
     * resolved path, refuses the whole row and nothing is deleted. An output that is already
     * gone is released and skipped, so a row whose temp file vanished can still be rejected.
     * With `$toTrashOnly` an output whose trash is not available refuses the row as well.
     *
     * @return Result<null>
     */
    private function deleteOutputs(StagedOutput $row, bool $toTrashOnly): Result
    {
        foreach ($row->files as $file) {
            if (!$file->role->holdsTemp() || self::isGone($file->tempPath)) {
                continue;
            }
            if (!is_file(WindowsLongPath::forPhp($file->tempPath))) {
                return Result::fileSystemFailure(LogText::name(basename($row->sourcePath)) . ': The staged output is not a file: ' . LogText::path($file->tempPath))
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $resolved = PathNormalizer::resolveReal($file->tempPath);
            if (!TempDirectoryNames::isOutputTempDirectory(dirname($file->tempPath))
                || $resolved === false
                || !TempDirectoryNames::isOutputTempDirectory(dirname(PathNormalizer::normalize($resolved)))) {
                return Result::fileSystemFailure(LogText::name(basename($row->sourcePath)) . ': The staged output is outside the output temp folder: ' . LogText::path($file->tempPath))
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $noTrash = $toTrashOnly ? $this->trashPaths->unavailableReason($file->finalPath) : '';
            if ($noTrash !== '') {
                return Result::fileSystemFailure(LogText::name(basename($row->sourcePath)) . ': The output was kept, because its trash cannot be used now. ' . $noTrash)
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        foreach ($row->files as $file) {
            // An Accept that was cut off may have copied a joined part to the trash, with no record.
            if (StagedOutputInstaller::isCopiedAhead($file) && !@unlink(WindowsLongPath::forPhp($file->finalPath))) {
                $this->logger->warning('Could not remove a copy from the trash: ' . LogText::path($file->finalPath), LogCategory::forClass(self::CATEGORY));
            }
            if (!$file->role->holdsTemp()) {
                continue;
            }
            if (self::isGone($file->tempPath)) {
                $this->outputTemps->release($file->tempPath);
                continue;
            }

            $removed = $this->trashPaths->unavailableReason($file->finalPath) === '' ? $this->moveToTrash($file, $row) : $this->unlink($file);
            if ($removed->isFailure()) {
                return Result::fileSystemFailure(LogText::name(basename($row->sourcePath)) . ': ' . ReaderMessage::of($removed))->withCause($removed)
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $this->outputTemps->release($file->tempPath);
        }

        return Result::success();
    }

    /** Whether nothing, not even a dangling link, is left at the path. */
    private static function isGone(string $path): bool
    {
        return !file_exists(WindowsLongPath::forPhp($path)) && !is_link(WindowsLongPath::forPhp($path));
    }

    /**
     * Moves one output to the trash and records it, so the Trash page lists it and retention
     * and Empty can reach it.
     *
     * @return Result<null>
     */
    private function moveToTrash(StagedFile $file, StagedOutput $row): Result
    {
        // The output goes to the folder of the task that staged it, because a Reject runs no task
        // of its own. The hint names the output's own run, so a reject that is ended before it
        // records the copy is recorded against the snapshot Accept reads.
        $folder = StagingTaskTrashFolder::of($this->taskRegistry, $row->taskKey);
        $trashResult = $this->trashPaths->getTrashVariantFile($file->finalPath, $file->finalPath, 'REJECTED', $folder, new TrashRecordHint(
            role: TrashCopyRole::REJECTED,
            mediaFileId: $row->mediaFileId,
            originalPath: $file->finalPath,
            jobId: $row->jobId,
            taskKey: $row->taskKey,
        ))
            ->log($this->resultHandler, __METHOD__);
        if ($trashResult->isFailure()) {
            return $trashResult;
        }

        $moved = $this->fileTransfer->move($file->tempPath, $trashResult->getValue(), TransferOptions::labeled('staged-reject'))
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return $moved;
        }

        $recorded = $this->trashCopies->record($row->mediaFileId, $row->jobId, $row->taskKey, $row->sourcePath, [[
            'role'          => TrashCopyRole::REJECTED,
            'filename'      => $trashResult->getValue(),
            'original_path' => $file->finalPath,
        ]], DbClock::now())->log($this->resultHandler, __METHOD__);
        if ($recorded->isFailure()) {
            return $recorded;
        }

        return Result::success();
    }

    /** @return Result<null> */
    private function unlink(StagedFile $file): Result
    {
        if (!@unlink(WindowsLongPath::forPhp($file->tempPath)) && is_file(WindowsLongPath::forPhp($file->tempPath))) {
            return Result::fileSystemFailure('The staged output could not be deleted: ' . LogText::path($file->tempPath));
        }

        return Result::success();
    }
}

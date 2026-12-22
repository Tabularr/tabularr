<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Exceptions\AbstractException;
use App\Core\Files\LongNameFailure;
use App\Core\Files\TransferFailure;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\WindowsLongPath;
use App\Core\ScriptTaskApi;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Rename\SidecarMove;
use App\Library\TitleTags\TitleTagProtection;
use App\Library\TitleTags\TitleTagRunEffect;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\ProvidesCommonServices;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\Tasks\Batch\Contracts\KeepsItsOwnUndoListInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Locking\FolderClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileUseCheckReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ReportFormatNames;
use App\Tasks\Batch\Results\RingStop;
use App\Tasks\Batch\Results\ShortenedNameReport;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Batch\Results\WrittenSubtitleTracksReport;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TimeLimit;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Staging\WaitWhenUnsureSentence;
use App\Tasks\User\Rename\RenameMoveList;
use Throwable;

#[ScriptTaskApi('The base class every batch task extends, which supplies dry run, claims, and reporting.')]
abstract class AbstractBatchProcessor implements ProcessorInterface
{
    use ProvidesCommonServices;

    protected readonly ResultHandler $resultHandler;

    private ?BatchContext $currentBatch = null;
    private ?bool $mutatesFilesCache = null;
    private ?bool $writesFilesCache = null;
    private ?bool $stagesOutputCache = null;
    /** @var array<int, array{key: string, label: string, type: string, scope: string}>|null */
    private ?array $resultColumnsCache = null;

    /**
     * The current item's live mutation claim, set by {@see claimFileForMutation()} when the
     * task decides a change will happen and released by the per-item `finally` in
     * {@see processBatch()}. The id and path pair is captured at acquire time, so release
     * targets the identity the claim was planted on even when processItem replaced the
     * file afterwards.
     */
    private ?FileMutationClaim $itemClaim = null;

    /** The job whose choice to ask connections is written down, so it is written once a run. */
    private int $askRecordedFor = 0;
    private int $itemClaimMediaFileId = 0;
    private ?string $itemClaimPath = null;
    /** @var list<string> */
    private array $itemClaimAlong = [];

    /**
     * The files that an item's claim in this batch held besides its own file, by their on-disk
     * key, such as the NFO that Move to Trash takes to the trash with its video. A file's change
     * made under that claim is no unserialized change when its own row reports it.
     *
     * @var array<string, true>
     */
    private array $claimedAlong = [];
    private ?FileUseVerdict $itemFileUseVerdict = null;

    /** @var array<string, array{string, string}> The old and the new path of each file whose move {@see writeMovesForUndo()} or {@see writeMovesAhead()} wrote down and that has no result yet, by its normalized old path. */
    private array $writtenMoves = [];

    /** @var array<string, list<array{string, string, string}>> The old and the new path of each sidecar whose move {@see writeMovesForUndo()} wrote down before its video moved, with the video's new path, by the video's normalized old path. */
    private array $writtenSidecars = [];

    /** Whether the batch in work wrote its moves down ahead itself, see {@see writeMovesAheadOfBatch()}, so its end takes out the moves it did not make. */
    private bool $batchWroteAhead = false;

    /** The run's results, which {@see settleMovesAhead()} takes the moves its files did not make out of between two batches. */
    private ?TaskResultRecorder $aheadRecorder = null;

    /** @var array<int, true> The items of the batch that {@see settleTogether()} settled, by object ID. */
    private array $settledTogether = [];

    /** The safety policy the current item's claim found protecting the file, which its skip names. */
    private ?TitleTagProtection $itemProtection = null;

    /** Whether the current item's claim found the file gone, which its no-op reports. */
    private bool $itemGoneBeforeChange = false;

    public function __construct(
        Config          $config,
        LoggerInterface $logger,
        ResultHandler   $resultHandler,
    ) {
        $this->initCommonServices($config, $logger);
        $this->resultHandler = $resultHandler;
    }

    public function getDefaultBatchMode(): string
    {
        return BatchMode::SINGLE;
    }

    public function getDefaultSearchMode(): string
    {
        return SearchMode::FILESYSTEM;
    }

    public function getSearchQuery(): ?BuiltQuery
    {
        return null;
    }

    /**
     * Called after run options are on Config and before discovery, whether by FileFilter or
     * by QUERY. A convert task seeds or trims the video-group include list here so both
     * discovery modes consume the same list.
     *
     * @return Result<null>
     */
    public function prepareDiscovery(): Result
    {
        return Result::success('prepareDiscovery: nothing to seed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    final public function processBatch(BatchContext $batch): void
    {
        $deadline = $batch->getDeadline();
        $this->currentBatch = $batch;
        $this->claimedAlong = [];
        $this->settledTogether = [];

        $itemCount = count($batch->getTaskRunFiles());
        $this->logger->debug('processBatch: starting batch with ' . $itemCount . ' items', LogCategory::forClass(self::class));

        $this->writeAskedConnectionsOfRun();
        $this->beforeBatch($batch);
        if (!$batch->shouldContinueBatch()) {
            $this->logger->debug('processBatch: batch stopped after beforeBatch', LogCategory::forClass(self::class));
            $this->settleBatchAhead();
            return;
        }

        // Per-file mutation claim: only a task that edits or renames the file in place
        // takes it, so two workers never mutate the same file at once. The claim is an
        // atomic 'processing' marker in runtime.job_listed_files (see FileMutationClaim and
        // TaskQueueRepository::tryClaimFileForProcessing).
        //
        // It is acquired at mutation time rather than up front. The task calls
        // {@see claimFileForMutation()} at the point it has decided a change will happen,
        // right after its dry-run gate and before the first mutating operation. Checking
        // whether a change is needed never writes a claim, so a run over files that need
        // no work performs zero claim transactions. The framework releases whatever was
        // claimed in the per-item `finally` below, so a claim cannot leak past its item.
        // Dry runs and file-safe tasks never claim.
        // A batch of several files is made before the first one is worked on, so a later one can
        // have moved by its turn. A batch of one was checked a moment ago.
        $checksForMoves = $itemCount > 1;
        // A file is finished once the loop moves past it, by every path through the loop, and the
        // last one with the batch.
        $previous = null;
        $taskRunFiles = array_values($batch->getTaskRunFiles());
        foreach ($taskRunFiles as $index => $taskRunFile) {
            if ($previous !== null) {
                $batch->itemFinished($previous);
            }
            $previous = $taskRunFile;
            // Stop is asked between two files, so the file in work is finished and no other is
            // started. The files left get no outcome and no row, and the sweep at the run's end
            // records them as not reached before the run was canceled.
            if ($deadline?->stopAsked()) {
                foreach (array_slice($taskRunFiles, $index) as $left) {
                    $batch->leaveNotReached($left);
                }
                break;
            }
            if ($deadline?->runLimitReached()) {
                $this->skipNotReached($taskRunFile, $batch, $deadline);
                continue;
            }
            // A file the task has settled for the whole batch, as the rename of its title folder
            // settles every file in it, moved by the task's own hand.
            if ($checksForMoves && $batch->getOutcome($taskRunFile) === null && $batch->takesMovedItem($taskRunFile)) {
                continue;
            }
            // Library access, before eligibility and before the claim. A run that reached
            // this loop through `bin/run.php --run` or a schedule never met the launch
            // refusal, and a run whose targets were discovered after launch could not have
            // been judged there. Nothing is attempted on a refused item: it resolves as a
            // read-only skip, which the run's closing sentence counts and names.
            $refusal = $this->readOnlyRefusal($taskRunFile, $batch);
            if ($refusal !== null) {
                $this->logger->debug(
                    'Skipping "' . LogText::path($taskRunFile->getRealPath()) . '": ' . $refusal,
                    LogCategory::forClass(self::class),
                );
                $batch->setOutcome($taskRunFile, ProcessOutcome::skippedReadOnly()->withReport(FileReport::summary($refusal)));
                continue;
            }

            if (!$this->shouldProcessItem($taskRunFile, $batch)) {
                $this->onSkippedItem($taskRunFile, $batch);
                $batch->setOutcome($taskRunFile, ProcessOutcome::skipped());
                continue;
            }

            $batch->getPacing()?->beforeItem($this->runOptions->getDelaySeconds());
            if ($deadline?->runLimitReached()) {
                $this->skipNotReached($taskRunFile, $batch, $deadline);
                continue;
            }

            // Fresh claim state per item; claimFileForMutation() fills it when the
            // task decides to mutate, and the finally releases it.
            $this->itemClaim = null;
            $this->itemClaimMediaFileId = 0;
            $this->itemClaimPath = null;
            $this->itemClaimAlong = [];
            $this->itemFileUseVerdict = null;
            $this->itemProtection = null;
            $this->itemGoneBeforeChange = false;

            // The FileCaptureScope's open, work and close is one try/finally that every
            // path traverses, the claim-timeout path and the processItem-failure path
            // included. The scope token is what keeps capture from staying latched open
            // and misrouting the job footer, keeps buffered claim-timeout lines, and
            // releases the per-file claim on an early exit.
            $fileScope = $batch->getTaskLogCapture()?->beginFileScope();
            // Announce the item being processed so its File(n/m) banner names the right
            // file.
            $batch->getPresenter()?->beginItem($taskRunFile);
            $startedMediaFileId = $taskRunFile->getMediaFileId() ?? 0;
            if ($startedMediaFileId > 0) {
                $batch->getProgressListener()->onItemStarted($startedMediaFileId, $taskRunFile->getRealPath());
            }
            try {
                $deadline?->beginFile();
                $this->beforeItem($taskRunFile, $batch);

                // FileInstaller reads this to hold the output for Staged Files rather than
                // install it. Set per item, because a worker drains many runs through one
                // processor instance.
                $taskRunFile->setHoldsOutput($this->holdsOutput());
                $taskRunFile->setTransferProgressCallback($this->transferProgressCallback($taskRunFile->getRealPath()));

                $processResult = $this->withNamedFormats($this->processItem($taskRunFile));
                if (!isset($this->settledTogether[spl_object_id($taskRunFile)])) {
                    $this->recordMovesForUndo($taskRunFile, $processResult);
                }
                // A file that changed, or would change, logs its report as its one result
                // line, the text the task monitor shows, and the processor's own success
                // message drops to verbose.
                $reportLine = $this->reportLine($processResult);
                // CommandRunner made the Events row of a tool that cannot run, which names the tool
                // first, so the task's wrapper of it stays in the file's log.
                $toolRefusal = $processResult->isFailure() ? self::toolRefusal($processResult) : null;
                $refusal = $processResult->isFailure() ? self::longNameRefusal($processResult) : null;
                $movRefusal = $processResult->isFailure() ? MovLanguageRefusal::in($processResult) : null;
                // Work the run limit stopped is logged at Info, as a file the limit left unreached
                // is, because an Error would make an Events page row for a stop the limit asked for.
                $runLimitStop = $processResult->isFailure() && $refusal === null && $movRefusal === null && $toolRefusal === null
                    && self::stoppedAtTheRunLimit($deadline);
                if ($reportLine !== null || $toolRefusal !== null) {
                    $processResult = $processResult->withLogLevel(LogLevel::Verbose);
                } elseif ($runLimitStop) {
                    $processResult = $processResult->withLogLevel(LogLevel::Info);
                }
                $processResult->log($this->resultHandler, __METHOD__);
                if ($reportLine !== null) {
                    $this->logger->info($reportLine);
                }

                // The file moved while the task looked at it or waited for its claim, so nothing was
                // changed yet, and the run looks at it again at its new place.
                if (($this->itemGoneBeforeChange || ($processResult->isFailure() && $this->itemClaim === null)) && $this->isTakenAway($taskRunFile, $batch)) {
                    continue;
                }

                // Safety net for the claim-at-mutation-time contract: a mutating task that
                // reports a durable change without ever having claimed ran its mutation
                // unserialized. Observable, never fatal. MutatingTaskMustClaimRule is the
                // build-time fence, and this catches a claim call on the wrong branch.
                if ($processResult->isSuccess()
                    && $this->itemClaim === null
                    && !isset($this->claimedAlong[PathNormalizer::onDiskKey(PathNormalizer::normalize($taskRunFile->getRealPath()))])
                    && $this->taskMutatesFiles()
                    && !$this->runOptions->isDryRun()
                    && $batch->getFileMutationClaim() !== null) {
                    $value = $processResult->getValue();
                    if ($value instanceof ProcessOutcome && $value->changed) {
                        $this->logger->warning(sprintf(
                            '%s changed "%s" without claimFileForMutation(). The mutation runs unserialized.',
                            static::class,
                            LogText::path($taskRunFile->getRealPath()),
                        ), LogCategory::forClass(self::class));
                    }
                }

                if ($this->itemProtection !== null && $this->itemClaim === null) {
                    // The claim refused the change, whatever the task made of that answer.
                    $batch->setOutcome($taskRunFile, ProcessOutcome::skippedProtected($this->itemProtection->policyName));
                } elseif ($refusal !== null) {
                    $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(
                        FileReport::summary(LongNameFailure::SUMMARY)->withDetail(FileReportDetail::text($refusal->getMessage())),
                    ));
                } elseif ($movRefusal !== null) {
                    // A copy into a MOV that would lose a language refused before FFmpeg ran.
                    $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(FileReport::summary($movRefusal->getMessage())));
                } elseif ($toolRefusal !== null) {
                    // A tool this file needs cannot run, so the file waits for it rather than fails.
                    $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(self::toolRefusalReport($toolRefusal)));
                } elseif ($runLimitStop) {
                    self::leaveStoppedAtTheRunLimit($taskRunFile, $batch, $deadline);
                } elseif ($processResult->isFailure()) {
                    // The failure's message is the reason the monitor shows under the file,
                    // so a reader does not have to open the per-file log to learn it.
                    $stopReason = self::timeLimitStopReason($deadline);
                    $transferFailure = self::transferFailure($processResult);
                    $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(match (true) {
                        $stopReason !== null      => FileReport::summary($stopReason),
                        $transferFailure !== null => self::transferFailureReport($transferFailure),
                        default                   => FileReport::failure($processResult),
                    }));
                } else {
                    if ($processResult->isDryRunNoOp()) {
                        // A dry run established that a real run would change something.
                        $batch->setOutcome($taskRunFile, ProcessOutcome::wouldChange());
                    } elseif ($processResult->isFileInUseNoOp()) {
                        // Left alone because something else is writing it, so the item is
                        // deferred rather than evaluated. The generic no-op branch below
                        // would report that the task looked and found nothing to do, when
                        // it never got to look and the next run must retry.
                        // A cause on the no-op itself, such as a hard link the policy skips,
                        // names the deferral when no file use check made it.
                        $cause = $processResult->getFailureReason();
                        $batch->setOutcome(
                            $taskRunFile,
                            match (true) {
                                $this->itemFileUseVerdict !== null => ProcessOutcome::deferredFor($this->itemFileUseVerdict),
                                $cause instanceof FileUseCause => ProcessOutcome::deferred($cause, reason: $processResult->getMessage())
                                    ->withReport(FileReport::summary('Deferred: ' . $cause->phrase())->withCode(FileUseCheckReport::code($cause))),
                                default => ProcessOutcome::deferred()->withReport(FileReport::summary(FileReport::REASON_IN_USE)),
                            },
                        );
                    } elseif (
                        // getStatus() rather than isNoOp()/isFailureOrNoOp(): the
                        // isFailure() guard above narrows past never, so PHPStan deems
                        // the check impossible.
                        $processResult->getStatus() === ResultStatus::NoOp && $batch->getOutcome($taskRunFile) === null) {
                        // Evaluated successfully but nothing to do. A task says why through
                        // ItemResult::unchanged(), and a bare no-op reports only the claim's
                        // own reason, because its log message is not text a person reads.
                        $batch->setOutcome($taskRunFile, $this->itemGoneBeforeChange
                            ? ProcessOutcome::unchanged(FileReport::summary(FileReport::REASON_GONE_BEFORE_CHANGE))
                            : ProcessOutcome::evaluated());
                    } else {
                        // Forward the processor's ProcessOutcome, or synthesize a
                        // neutral evaluated outcome from a bare success Result.
                        $this->storeItemOutcome($taskRunFile, $batch, $processResult);
                    }

                    $this->afterItemSuccess($taskRunFile, $batch);
                }
            } catch (Throwable $e) {
                if ($this->itemClaim === null && $this->isTakenAway($taskRunFile, $batch)) {
                    continue;
                }
                $this->logger->warning('Exception processing item: ' . $e->getMessage(), LogCategory::forClass(self::class));
                $this->handleItemException($e, $taskRunFile, $batch);
                $stopReason = self::timeLimitStopReason($deadline);
                if (self::stoppedAtTheRunLimit($deadline)) {
                    self::leaveStoppedAtTheRunLimit($taskRunFile, $batch, $deadline);
                } elseif ($stopReason !== null) {
                    $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::summary($stopReason)));
                }
            } finally {
                $this->settleWrittenMove($taskRunFile->getRealPath(), []);
                $this->settleWrittenSidecars($taskRunFile->getRealPath(), []);
                // A file stopped at a limit is one that failed or threw with the limit passed.
                // Work that succeeded keeps its outcome, even when its install finished late.
                $this->afterItem($taskRunFile, $batch);
                $deadline?->endFile();
                // close() flushes the per-file capture and detaches the scope in one
                // idempotent, finally-safe call.
                $fileLog = $fileScope?->close();
                if ($fileLog !== null) {
                    $taskRunFile->setItemDataValue('__file_log', $fileLog);
                }
                // Per-file status is emitted by BatchItemProcessor, after the
                // authoritative outcome is persisted. Nothing is emitted here.
                $this->releaseItemClaim();
            }

            // It runs whatever Remove Temporary Tracks says, because a task also resets the
            // shared processors here. The helpers that hold extracted tracks read that option.
            $this->processItemCleanup($taskRunFile);
        }

        $this->settleBatchAhead();
        $this->afterBatch($batch);
        $this->currentBatch = null;
    }

    /**
     * Writes down the moves of the batch's files before the first of them moves, for a task whose plan of its
     * renames is made for each batch, as Rename Files in Media Manager makes it from what Sonarr or Radarr
     * suggests for a title, through {@see writeMovesAhead()} and the task's own {@see movesAheadOf()}. A task
     * whose run has its plan from its start takes {@see \App\Tasks\Batch\Contracts\WritesMovesAheadInterface}
     * instead, whose batches the batch processor writes down. The moves the batch's files did not make leave
     * the list when the batch ends.
     */
    protected function writeMovesAheadOfBatch(BatchContext $batch): void
    {
        $recorder = $this->getResultRecorder();
        if ($recorder === null || $this instanceof \App\Tasks\Batch\Contracts\WritesMovesAheadInterface) {
            return;
        }
        $this->writeMovesAhead(array_values(array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $batch->getTaskRunFiles())), $recorder)
            ->log($this->resultHandler, __METHOD__);
        $this->batchWroteAhead = true;
    }

    /** Takes out of the list each move {@see writeMovesAheadOfBatch()} wrote down that its file did not make. */
    private function settleBatchAhead(): void
    {
        if ($this->batchWroteAhead) {
            $this->batchWroteAhead = false;
            $this->settleMovesAhead();
        }
    }

    /**
     * Whether the item's file moved while the task had it in hand and before it changed anything,
     * so the batch is done with it, as {@see BatchContext::takesMovedItem()} says. The claim is
     * given back first, because it names the file by what it was.
     */
    private function isTakenAway(TaskRunFile $taskRunFile, BatchContext $batch): bool
    {
        $this->releaseItemClaim();
        if (!$batch->takesMovedItem($taskRunFile)) {
            return false;
        }
        $this->processItemCleanup($taskRunFile);

        return true;
    }

    /**
     * Releases the item's claim, if it has one, against the identity captured at acquire time,
     * because processItem may have replaced the file since.
     */
    private function releaseItemClaim(): void
    {
        $this->itemClaim?->release($this->itemClaimMediaFileId, $this->itemClaimPath, $this->itemClaimAlong);
        $this->itemClaim = null;
        $this->itemClaimMediaFileId = 0;
        $this->itemClaimPath = null;
        $this->itemClaimAlong = [];
    }

    /**
     * Resolves a file the run limit left unreached, and records that the limit applied. A file whose
     * result beforeBatch() set keeps it, because its title folder, for one, is renamed already.
     */
    private function skipNotReached(TaskRunFile $taskRunFile, BatchContext $batch, TaskDeadline $deadline): void
    {
        if (self::isSettled($batch->getOutcome($taskRunFile))) {
            return;
        }
        $deadline->markRunLimitApplied();
        $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_RUN_TIME_LIMIT)));
    }

    /**
     * The task-log line for a file that changed or would change and carries a report, or
     * null for every other result.
     *
     * @param Result<mixed> $result
     */
    private function reportLine(Result $result): ?string
    {
        if (!$result->isSuccess()) {
            return null;
        }
        $outcome = $result->getValue();
        if (!$outcome instanceof ProcessOutcome || !($outcome->changed || $outcome->wouldChange) || $outcome->report === null) {
            return null;
        }
        $line = ReportFormatNames::logLine($outcome->report, $this->config->settingBool('ui.mediainfo_friendly_labels'));

        return $line === '' ? null : $line;
    }

    /**
     * Whether this run asks connections to rescan after its changes, which its Undo writes down and
     * follows. A task whose plan holds the choice answers from its plan.
     */
    protected function askedConnectionsForUndo(): bool
    {
        return $this->runOptions->isAskConnectionsToRescan();
    }

    /**
     * Writes the moves a task is about to make down on the disk, for the run's Undo, by the path each file
     * has and the one it gets, because a computer that loses its power keeps the move and loses what was
     * not on the disk. The result of each file says whether its move was made, and takes one that was not
     * out of the list again. A failure means that Undo would not know the moves, so the caller makes none.
     *
     * The sidecars that follow the file, as the sidecar row the task wrote down before holds them, go
     * into the list in the same write, before the file's move, so a run stopped after the file and its
     * sidecars moved leaves Undo knowing them all, and one that was not made leaves the list again too.
     *
     * @param array<array-key, string> $moves
     * @param list<SidecarMove> $sidecars the sidecars that follow the first file of `$moves`
     * @return Result<null>
     */
    protected function writeMovesForUndo(array $moves, array $sidecars = []): Result
    {
        $recorder = $this->getResultRecorder();

        return $recorder === null
            ? Result::success('The moves are written down.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : $this->writeMovesTo($recorder, $moves, $sidecars);
    }

    /**
     * Writes the moves down in the run's Undo list, the last of them synced, which takes the ones before
     * it along. A move {@see writeMovesAhead()} wrote down already is not written again, and one it wrote
     * with another new path, as for a file that got another name at its new folder, is taken out first.
     *
     * @param array<array-key, string> $moves
     * @param list<SidecarMove> $sidecars the sidecars that follow the first file of `$moves`, written before it
     * @return Result<null>
     */
    private function writeMovesTo(TaskResultRecorder $recorder, array $moves, array $sidecars = []): Result
    {
        $this->writeAskedConnections($recorder);
        $video = array_key_first($moves);
        $unwritten = [];
        foreach ($moves as $oldPath => $newPath) {
            $written = $this->writtenMoves[PathNormalizer::normalize((string) $oldPath)] ?? null;
            if ($written !== null && $written[1] === $newPath) {
                continue;
            }
            if ($written !== null) {
                RenameMoveList::takeBack($recorder, $written[0], $written[1]);
            }
            $unwritten[(string) $oldPath] = $newPath;
        }
        if ($video !== null && $sidecars !== []) {
            $written = $this->writeSidecarsTo($recorder, (string) $video, $moves[$video], $sidecars, $unwritten === []);
            if ($written->isFailure()) {
                return $written;
            }
        }
        $last = array_key_last($unwritten);
        foreach ($unwritten as $oldPath => $newPath) {
            // The write that is synced to the disk takes the ones before it along.
            if (!RenameMoveList::record($recorder, (string) $oldPath, $newPath, isSynced: $oldPath === $last)) {
                return Result::databaseFailure('The data folder took no note of the rename')->withCategory(LogCategory::forClass(self::class));
            }
            $this->writtenMoves[PathNormalizer::normalize((string) $oldPath)] = [(string) $oldPath, $newPath];
        }

        return Result::success('The moves are written down.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the sidecars of the video at `$videoPath`, which goes to `$newVideoPath`, into the list, the
     * last of them synced where no move of the video follows them in the same write.
     *
     * @param list<SidecarMove> $sidecars
     * @return Result<null>
     */
    private function writeSidecarsTo(TaskResultRecorder $recorder, string $videoPath, string $newVideoPath, array $sidecars, bool $syncLast): Result
    {
        $key = PathNormalizer::normalize($videoPath);
        $last = array_key_last($sidecars);
        foreach ($sidecars as $index => $sidecar) {
            if (!RenameMoveList::recordSidecar($recorder, $sidecar->oldPath, $sidecar->newPath, $newVideoPath, isSynced: $syncLast && $index === $last)) {
                return Result::databaseFailure('The data folder took no note of the rename')->withCategory(LogCategory::forClass(self::class));
            }
            $this->writtenSidecars[$key][] = [$sidecar->oldPath, $sidecar->newPath, $newVideoPath];
        }

        return Result::success('The sidecars are written down.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether {@see writeMovesForUndo()} wrote this sidecar's move down with the move of the video at
     * `$videoPath` in the step that runs now, so the task does not write it a second time.
     */
    protected function isSidecarWrittenDown(string $videoPath, SidecarMove $move): bool
    {
        $pair = [PathNormalizer::normalize($move->oldPath), PathNormalizer::normalize($move->newPath)];

        return array_any(
            $this->writtenSidecars[PathNormalizer::normalize($videoPath)] ?? [],
            static fn(array $written): bool => [PathNormalizer::normalize($written[0]), PathNormalizer::normalize($written[1])] === $pair,
        );
    }

    /**
     * Gives the sidecar moves of `$moved` that {@see writeMovesForUndo()} did not write down before the video
     * at `$videoPath` moved, and takes each one it wrote down that was not made out of the list again.
     *
     * @param list<array{string, string}> $moved
     * @return list<array{string, string}>
     */
    private function settleWrittenSidecars(string $videoPath, array $moved): array
    {
        $key = PathNormalizer::normalize($videoPath);
        $written = $this->writtenSidecars[$key] ?? [];
        unset($this->writtenSidecars[$key]);
        if ($written === []) {
            return $moved;
        }
        $pair = static fn(string $from, string $to): string => PathNormalizer::normalize($from) . "\0" . PathNormalizer::normalize($to);
        $writtenPairs = [];
        foreach ($written as [$from, $to]) {
            $writtenPairs[$pair($from, $to)] = true;
        }
        $movedPairs = [];
        foreach ($moved as [$from, $to]) {
            $movedPairs[$pair($from, $to)] = true;
        }
        clearstatcache();
        foreach ($written as [$from, $to, $newVideoPath]) {
            if (!isset($movedPairs[$pair($from, $to)]) && (file_exists(WindowsLongPath::forPhp($from)) || !file_exists(WindowsLongPath::forPhp($to)))) {
                RenameMoveList::takeBackSidecar($this->getResultRecorder() ?? $this->aheadRecorder, $from, $to, $newVideoPath);
            }
        }

        return array_values(array_filter($moved, static fn(array $move): bool => !isset($writtenPairs[$pair($move[0], $move[1])])));
    }

    /**
     * Writes down the moves of a batch of files before the first of them moves, for a task that takes
     * {@see \App\Tasks\Batch\Contracts\WritesMovesAheadInterface}: the title folders the media servers are
     * owed for, what Sonarr and Radarr record for each file, and the run's Undo list, each with one sync,
     * so every file of the batch has all three on the disk before any of them moves. Each file's own step
     * then writes only what differs, as for a file that got another name at its new folder. A failure
     * leaves each file to write its own as it moves, as the file of a task that knows nothing ahead does.
     * The moves of the batch before that its files did not make are taken out first.
     *
     * @param list<string> $paths
     * @return Result<null>
     */
    public function writeMovesAhead(array $paths, ?TaskResultRecorder $recorder): Result
    {
        $this->settleMovesAhead();
        $moves = $recorder === null || !$this instanceof RecordsMovesForUndoInterface || $this->runOptions->isDryRun() ? [] : $this->movesAheadOf($paths);
        if ($recorder === null || $moves === []) {
            return Result::noOp('No move is known ahead.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->aheadRecorder = $recorder;
        $this->announceMovesAhead(array_map(static fn(string|int $oldPath, string $newPath): array => [(string) $oldPath, $newPath], array_keys($moves), array_values($moves)));
        $kept = $this->keepRecordsAhead($moves)?->log($this->resultHandler, __METHOD__);
        if ($kept?->isFailure() === true) {
            return $kept;
        }

        return $this->writeMovesTo($recorder, $moves);
    }

    /**
     * Takes each move that {@see writeMovesAhead()} wrote down and its file did not make out of the Undo list
     * again, as for a file the run left out before it reached the task, which the batch processor asks for
     * before the next batch is written down and at the end of the run.
     */
    public function settleMovesAhead(): void
    {
        foreach ($this->writtenMoves as [$oldPath]) {
            $this->settleWrittenMove($oldPath, []);
        }
        foreach (array_keys($this->writtenSidecars) as $videoPath) {
            $this->settleWrittenSidecars((string) $videoPath, []);
        }
    }

    /**
     * Where each of these files goes, by its path, for a task that knows it before it works on the file,
     * which leaves out a file it does not move or moves in another way. Nothing for a task that does not.
     *
     * @param list<string> $paths
     * @return array<string, string>
     */
    protected function movesAheadOf(array $paths): array
    {
        return [];
    }

    /**
     * Writes down what Sonarr and Radarr record for the files of {@see writeMovesAhead()}, as the task's own
     * step writes it for each file, or null for a task that writes none.
     *
     * @param array<string, string> $moves
     * @return ?Result<null>
     */
    protected function keepRecordsAhead(array $moves): ?Result
    {
        return null;
    }

    /**
     * Tells the run of the files of {@see writeMovesAhead()}, so it writes down the title folders the media
     * servers are owed for, as each file's move tells it.
     *
     * @param list<array{string, string}> $moves
     */
    protected function announceMovesAhead(array $moves): void {}

    /**
     * Writes down whether the run asks connections to rescan before the first file of a task that writes its
     * list for Undo itself, {@see KeepsItsOwnUndoListInterface}, because a run that took the choice from its
     * option tiers stores it nowhere else, and such a task writes no move through {@see writeMovesForUndo()},
     * which writes it with the first move of every other task. A dry run moves nothing and writes nothing.
     */
    private function writeAskedConnectionsOfRun(): void
    {
        $recorder = $this->getResultRecorder();
        if ($this instanceof KeepsItsOwnUndoListInterface && $recorder !== null && !$this->runOptions->isDryRun()) {
            $this->writeAskedConnections($recorder);
        }
    }

    /** Writes down once for each run whether it asks connections to rescan, which its Undo then does too. */
    private function writeAskedConnections(TaskResultRecorder $recorder): void
    {
        if ($this->askRecordedFor !== $recorder->jobId()) {
            $this->askRecordedFor = $recorder->jobId();
            RenameMoveList::recordAskedConnections($recorder, $this->askedConnectionsForUndo());
        }
    }

    /**
     * Gives the moves of `$moves` that Undo does not know yet, and takes the one that
     * {@see writeMovesForUndo()} wrote down for the file at `$oldPath` out of the list when it was not made.
     *
     * @param list<array{string, string}> $moves
     * @return list<array{string, string}>
     */
    private function settleWrittenMove(string $oldPath, array $moves): array
    {
        $key = PathNormalizer::normalize($oldPath);
        $written = $this->writtenMoves[$key] ?? null;
        if ($written === null) {
            return $moves;
        }
        unset($this->writtenMoves[$key]);
        $others = array_values(array_filter($moves, static fn(array $move): bool => array_map(PathNormalizer::normalize(...), $move) !== array_map(PathNormalizer::normalize(...), $written)));
        if (count($others) < count($moves)) {
            return $others;
        }
        [$oldPath, $newPath] = $written;
        clearstatcache();
        // A step after the move can fail too, and the file is at its new path then.
        if (file_exists(WindowsLongPath::forPhp($oldPath)) || !file_exists(WindowsLongPath::forPhp($newPath))) {
            RenameMoveList::takeBack($this->getResultRecorder() ?? $this->aheadRecorder, $oldPath, $newPath);
        }

        return $moves;
    }

    /**
     * Writes down the moves of a file a task that takes {@see RecordsMovesForUndoInterface} changed,
     * right after the task returns, so the run's Undo puts the file back: the move from the file's
     * path to its {@see OutputKind::Move} output, or to a path its file was registered at anew
     * after it left its own, unless {@see writeMovesForUndo()} wrote that one before it was made, and each
     * sidecar that followed it. A sidecar renamed beside a file that
     * kept its path is written down as a move of its own, because no move of a file takes it back.
     * A dry run moves nothing and writes nothing.
     *
     * @param Result<mixed> $result
     */
    private function recordMovesForUndo(TaskRunFile $taskRunFile, Result $result): void
    {
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        if (!$this instanceof RecordsMovesForUndoInterface || !$outcome instanceof ProcessOutcome || !$outcome->changed) {
            return;
        }
        $oldPath = $taskRunFile->getRealPath();
        $newPath = '';
        /** @var list<array{string, string}> $moves */
        $moves = [];
        foreach ($outcome->outputs as $output) {
            $moved = $output->kind === OutputKind::Move
                || ($output->kind === OutputKind::AddIndependent && !file_exists(WindowsLongPath::forPhp($oldPath)));
            if ($moved && $output->path !== $oldPath) {
                $newPath = $output->path;
                $moves[] = [$oldPath, $newPath];
            }
        }
        /** @var list<array{string, string}> $sidecars */
        $sidecars = [];
        foreach ($outcome->outputs as $output) {
            if ($output->kind === OutputKind::MoveAuxiliary && $output->fromPath !== null && $output->fromPath !== $output->path) {
                $sidecars[] = [$output->fromPath, $output->path];
            }
        }
        $sidecars = $this->settleWrittenSidecars($oldPath, $sidecars);
        if ($moves === [] && $sidecars === []) {
            return;
        }
        $moves = $this->settleWrittenMove($oldPath, $moves);
        $recorder = $this->getResultRecorder();
        if ($recorder !== null) {
            $this->writeAskedConnections($recorder);
        }
        foreach ($moves as [$from, $to]) {
            if (!RenameMoveList::record($recorder, $from, $to)) {
                $this->logger->warning('The move of ' . LogText::path($from) . NameMark::fromStars(' was not written down, so *Undo* does not put it back.'), LogCategory::forClass(self::class));
            }
        }
        foreach ($sidecars as [$from, $to]) {
            if ($newPath === '') {
                RenameMoveList::record($recorder, $from, $to);
            } else {
                RenameMoveList::recordSidecar($recorder, $from, $to, $newPath);
            }
        }
    }

    /**
     * The result with its message naming the formats its report lists as the media table names
     * them, TrueHD for MediaInfo's "MLP FBA", while the setting that turns those names on is on,
     * because the run's log is written once and reads as the task monitor does. A message that does
     * not carry the report's own log line, such as one a task wrote itself, is left as it is.
     *
     * @param Result<mixed> $result
     * @return Result<mixed>
     */
    private function withNamedFormats(Result $result): Result
    {
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        if (!$outcome instanceof ProcessOutcome || $outcome->report === null || !$this->config->settingBool('ui.mediainfo_friendly_labels')) {
            return $result;
        }
        $raw = $outcome->report->toLogLine();
        $named = ReportFormatNames::logLine($outcome->report, true);
        if ($raw === $named || !str_contains($result->getMessage(), $raw)) {
            return $result;
        }
        $category = $result->getCategory();

        return $category === null
            ? Result::successWithObject($outcome, str_replace($raw, $named, $result->getMessage()), $result->getLogLevel())
            : Result::successWithObject($outcome, str_replace($raw, $named, $result->getMessage()), $result->getLogLevel())->withCategory($category);
    }

    /**
     * Whether the run's time limit, rather than the file's, passed while the file was in work, so the
     * file's failure is the stop the limit asked for. A file starts only while the run has time left.
     */
    private static function stoppedAtTheRunLimit(?TaskDeadline $deadline): bool
    {
        return $deadline?->reachedLimit() === TimeLimit::PerRun;
    }

    /**
     * Leaves a file whose work the run limit stopped for the next run, which does its work from the
     * start, as it leaves a file the limit did not reach, and records that the limit applied.
     */
    private static function leaveStoppedAtTheRunLimit(TaskRunFile $taskRunFile, BatchContext $batch, ?TaskDeadline $deadline): void
    {
        $deadline?->markRunLimitApplied();
        $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(FileReport::summary(FileReport::REASON_RUN_TIME_LIMIT_STOPPED)));
    }

    /** The reason a failed file names when a time limit stopped it, or null when none did. */
    private static function timeLimitStopReason(?TaskDeadline $deadline): ?string
    {
        $limit = $deadline?->reachedLimit();
        if ($deadline === null || $limit === null) {
            return null;
        }
        if ($limit === TimeLimit::PerRun) {
            $deadline->markRunLimitApplied();
        }
        return $deadline->stopReason($limit);
    }

    /**
     * The command in a failure's cause chain that never ran because its tool cannot run, or
     * null. {@see \App\Core\Process\CommandRunner} gives that failure the tool as its reason.
     *
     * @param Result<mixed> $failure
     * @return Result<mixed>|null
     */
    private static function toolRefusal(Result $failure): ?Result
    {
        for ($result = $failure; $result !== null; $result = $result->getCause()) {
            if ($result->getFailureReason() instanceof ExternalTool) {
                return $result;
            }
        }

        return null;
    }

    /**
     * The report of a file a tool it needs cannot run for, which names the tool. A tool that is not
     * installed is the cause itself, so that diagnosis is the summary. Any other fault, such as a
     * desktop build where the command-line one belongs, is summed up as the tool that cannot run,
     * with its diagnosis below, because the summary is a reason {@see BlockedReasons} reads as
     * blocked and a diagnosis that quotes a path has no fixed words. Where to set the tool's
     * location follows.
     *
     * @param Result<mixed> $refusal
     */
    private static function toolRefusalReport(Result $refusal): FileReport
    {
        $tool = $refusal->getFailureReason();
        $label = $tool instanceof ExternalTool ? $tool->label() : '';
        $message = trim($refusal->getMessage());
        $fix = str_ends_with($message, ToolAvailability::FIX_HINT) ? ToolAvailability::FIX_HINT : '';
        $diagnosis = trim(substr($message, 0, \strlen($message) - \strlen($fix)));
        $notInstalled = sprintf(ToolAvailability::NOT_INSTALLED, $label);
        $report = $diagnosis === $notInstalled
            ? FileReport::summary(rtrim($notInstalled, '.'))
            : FileReport::summary(sprintf(FileReport::REASON_TOOL_CANNOT_RUN, $label))->withDetail(FileReportDetail::text($diagnosis));

        return $fix === '' ? $report : $report->withDetail(FileReportDetail::text($fix));
    }

    /**
     * The Result in `$failure`'s cause chain that {@see \App\Core\Files\FileTransfer} gave a
     * {@see TransferFailure} reason, because a share stopped answering or the read-only
     * attribute refused a move, or null.
     *
     * @param Result<mixed> $failure
     * @return Result<mixed>|null
     */
    private static function transferFailure(Result $failure): ?Result
    {
        for ($result = $failure; $result !== null; $result = $result->getCause()) {
            if ($result->getFailureReason() instanceof TransferFailure) {
                return $result;
            }
        }

        return null;
    }

    /**
     * The report of a file whose move or copy failed for a {@see TransferFailure} reason. The
     * failure's first line is the sentences that say what happened and what to do, and its
     * later lines are the system's own words, which the monitor shows as output.
     *
     * @param Result<mixed> $failure
     */
    private static function transferFailureReport(Result $failure): FileReport
    {
        $reason = $failure->getFailureReason();
        $summary = $reason instanceof TransferFailure ? $reason->summary() : $failure->getMessage();
        $lines = preg_split('/\R/u', trim($failure->getMessage()), 2) ?: [''];
        $report = FileReport::summary($summary)->withDetail(FileReportDetail::text(trim($lines[0])));
        $technical = trim($lines[1] ?? '');

        return $technical === '' ? $report : $report->withDetail(FileReportDetail::output($technical));
    }

    /**
     * The outermost Result in `$failure`'s cause chain that refused a name, or null. A
     * processor that wraps the refusal still skips the file before any tool runs.
     *
     * @param Result<mixed> $failure
     * @return Result<mixed>|null
     */
    private static function longNameRefusal(Result $failure): ?Result
    {
        for ($result = $failure; $result !== null; $result = $result->getCause()) {
            if ($result->getFailureReason() === LongNameFailure::Refused) {
                return $result;
            }
        }

        return null;
    }

    /**
     * A skipped item whose reason is its report and reaches the per-file task log. The
     * level is Info because the task-log capture records Info and above.
     *
     * @return Result<ProcessOutcome>
     */
    protected function skippedItem(TaskSkip|string $reason, string $category): Result
    {
        return ItemResult::skipped($reason)->withCategory($category);
    }

    /**
     * Claim the per-file mutation lock for the item the task is about to change.
     *
     * The contract: a mutating task calls this at the point it has decided a change will
     * happen, right after its dry-run gate and before the first mutating operation. Merely
     * checking whether a change is needed must never claim. The framework releases the
     * claim in the per-item `finally` once the item is done, so a task never releases
     * explicitly and a claim cannot leak.
     *
     * It is a success no-op on a dry run, a file-safe task, a job-less run, and a repeat call
     * for the same item. A file a title tag safety policy protects is refused first, with or
     * without a job, because a policy may have been added since the run started. Evaluation runs
     * unclaimed, so the file may have been mutated or renamed by another worker between the
     * decision and the acquire. After acquiring, this re-verifies the file still exists and
     * returns a no-op Result when it vanished, which the task returns as-is: the item resolves
     * evaluated and the next run re-evaluates the file's new state. A claim held by a live
     * worker past the timeout returns a failure Result, which the task also returns as-is,
     * and the item resolves failed rather than being dropped.
     *
     * Usage inside processItem(), immediately before mutating:
     *
     *     $claim = $this->claimFileForMutation($taskRunFile);
     *     if ($claim->isFailureOrNoOp()) {
     *         return $claim;
     *     }
     *
     * The ProcessOutcome side of the declared union is never populated. It exists so the
     * non-success passthrough type-checks against processItem()'s declared
     * Result<ProcessOutcome> without re-wrapping at every call site.
     *
     * @param list<string> $alsoChanges Other files the mutation moves with this one, whose use
     *        or protection holds this item too, as renaming a folder link moves every file below it.
     *        Each is claimed with the item, so no other run changes it meanwhile, and the run
     *        lists it while it holds it. See docs/TASK_ENGINE.md "Files that move along".
     * @return Result<ProcessOutcome|null>
     */
    protected function claimFileForMutation(TaskRunFile $taskRunFile, array $alsoChanges = []): Result
    {
        if ($this->runOptions->isDryRun() || !$this->taskMutatesFiles()) {
            return Result::success('Claim not needed (dry run / file-safe task).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->itemClaim !== null) {
            return Result::success('File already claimed for this item.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $protected = $this->refuseProtected([$taskRunFile->getRealPath(), ...$alsoChanges]);
        if ($protected->isFailureOrNoOp()) {
            return $protected;
        }

        // The file as the tool is about to read it, which the install compares before the file
        // goes to the trash, with a job or without one.
        $taskRunFile->noteOriginalAsRead();

        // Read the batch context tolerantly: a directly-invoked processItem() has no batch
        // and therefore nothing to claim against, the same no-op as a job-less run.
        $claim = $this->currentBatch?->getFileMutationClaim();
        if ($claim === null) {
            return Result::success('Claim skipped (no job-bound claim backend).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $mediaFileId = $taskRunFile->getMediaFileId() ?? 0;
        $path = $taskRunFile->getRealPath();
        $claimTimeout = $this->config->settingInt('tasks.file_lock_timeout_seconds');

        $claimResult = $claim->acquire($mediaFileId, $path, $claimTimeout, $alsoChanges)
            ->log($this->resultHandler, __METHOD__);
        if ($claimResult->isFailure()) {
            return $claimResult;
        }

        // Register for the framework's finally-release BEFORE the staleness check,
        // so even the vanished-file branch releases through the one exit path.
        $this->itemClaim = $claim;
        $this->itemClaimMediaFileId = $mediaFileId;
        $this->itemClaimPath = $path;
        $this->itemClaimAlong = $alsoChanges;
        foreach ($alsoChanges as $along) {
            $this->claimedAlong[PathNormalizer::onDiskKey(PathNormalizer::normalize($along))] = true;
        }

        // Stale-decision guard: evaluation ran unclaimed, so another worker may
        // have renamed/replaced the file since the task decided to mutate it. A link whose
        // target moved earlier in the same run is still there to move. A file whose folder an
        // earlier item moved is checked where it is now.
        $currentPath = $this instanceof RelocatesSourcesInterface && $path !== ''
            ? ($this->relocatedSource($path) ?? $path)
            : $path;
        if ($currentPath !== '' && !file_exists(WindowsLongPath::forPhp($currentPath)) && !is_link(WindowsLongPath::forPhp($currentPath))) {
            $this->itemGoneBeforeChange = true;
            return Result::noOp(
                'File changed since evaluation ("' . LogText::path($path) . '"). Mutation is skipped.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Second half of the same staleness question. The batch-admission in-use check ran
        // before the batch started, so an external writer that arrived since would
        // otherwise be discovered by overwriting its work. Asked again here, the last
        // instruction before the file is mutated, the window shrinks from the whole batch
        // to the next few microseconds. Only an InUse skips; an Unknown proceeds, as at
        // admission.
        // Non-nullsafe: the claim lookup above already returned when there was no
        // batch, so reaching here proves the context exists.
        // A file an earlier item moved with its folder has moved already, so its use decides
        // nothing, and deferring it would leave its row at the old path.
        $inspector = $this->currentBatch->getFileUseInspector();
        if ($inspector !== null && $currentPath !== '' && $currentPath === $path && $this->runOptions->isCheckFileUse()) {
            $verdict = self::firstInUse($inspector, $currentPath, $alsoChanges);
            if ($verdict !== null) {
                $this->itemFileUseVerdict = $verdict;
                return Result::fileInUseNoOp(
                    'Skipping mutation of "' . LogText::path($path) . '": ' . $verdict->describe() . '.',
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('File claimed for mutation.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What this item's batch answers about the files that trade names with it, as one value a task can
     * pass on.
     */
    protected function ringTurn(TaskRunFile $taskRunFile): RingTurn
    {
        return new RingTurn(
            $this->ringStop(...),
            fn(array $files, array $alongside): ?RingStop => $this->claimRing($taskRunFile, $files, $alongside),
            fn(RingStop $stop, TaskSkip $skip): Result => $this->stoppedRing($taskRunFile, $stop, $skip),
            $this->settleTogether(...),
        );
    }

    /**
     * What keeps files from trading names, or null when nothing does. The files get their new names
     * together or not at all, so each one is asked what an item of its own would be asked: whether
     * another program has it open, whether it may be written, whether a safety policy protects it, and
     * whether the batch holds it.
     *
     * @param non-empty-list<string> $files The files that trade names.
     * @param list<string> $alongside The subtitles and other files that go with them.
     */
    protected function ringStop(array $files, array $alongside): ?RingStop
    {
        $batch = $this->currentBatch;
        $inspector = $this->runOptions->isCheckFileUse() ? $batch?->getFileUseInspector() : null;
        foreach ([...$files, ...$alongside] as $path) {
            $verdict = $inspector?->inspect($path);
            if ($verdict?->isInUse() === true) {
                return new RingStop($path, $verdict->describe(), $verdict);
            }
        }
        $present = array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $batch?->getTaskRunFiles() ?? []);
        foreach ($files as $path) {
            $why = $this->readOnlyRefusalAt($path, $batch)
                ?? $this->protectionAt($path, $batch)
                ?? ($batch === null || in_array($path, $present, true) ? null : ($batch->whyLeftOut($path) ?? 'This run does not rename it.'));
            if ($why !== null) {
                return new RingStop($path, $why);
            }
        }

        return null;
    }

    /**
     * Claims the item with the other files it trades names with, once {@see ringStop()} finds nothing
     * that keeps them from it, and gives what does otherwise. A claim the item holds already is given
     * back first, because the files of a ring can be others than those it was taken for.
     *
     * @param non-empty-list<string> $files The item's path among them.
     * @param list<string> $alongside
     */
    protected function claimRing(TaskRunFile $taskRunFile, array $files, array $alongside): ?RingStop
    {
        $stop = $this->ringStop($files, $alongside);
        if ($stop !== null) {
            return $stop;
        }
        $this->releaseItemClaim();
        $claimed = $this->claimFileForMutation($taskRunFile, [...array_values(array_diff($files, [$taskRunFile->getRealPath()])), ...$alongside]);

        return $claimed->isFailureOrNoOp() ? new RingStop($taskRunFile->getRealPath(), ReaderMessage::of($claimed), $this->itemFileUseVerdict) : null;
    }

    /**
     * Settles items of the batch that changed together, such as files that traded names, at the moment
     * they changed: each has its outcome, its moves are written down for Undo, and the library lists them
     * all where they are now. A run stopped before the next item has nothing of the trade left to do.
     *
     * @param array<string, ProcessOutcome> $outcomes By the path each file had.
     */
    protected function settleTogether(array $outcomes): void
    {
        $batch = $this->currentBatch;
        if ($batch === null) {
            return;
        }
        $settled = [];
        foreach ($batch->getTaskRunFiles() as $taskRunFile) {
            $outcome = $outcomes[$taskRunFile->getRealPath()] ?? null;
            if ($outcome !== null) {
                $batch->setOutcome($taskRunFile, $outcome);
                $this->recordMovesForUndo($taskRunFile, Result::successWithObject($outcome));
                $this->settledTogether[spl_object_id($taskRunFile)] = true;
                $settled[] = $taskRunFile;
            }
        }
        $batch->reconcileItems($settled);
    }

    /** Why a safety policy keeps the file at `$path` from this run's change, in words a person reads, or null. */
    private function protectionAt(string $path, ?BatchContext $batch): ?string
    {
        $protection = $batch?->getTitleTagPolicies()?->protectionOf($path, $this->titleTagRunEffect())->log($this->resultHandler, __METHOD__);
        if ($protection === null) {
            return null;
        }
        if ($protection->isFailure()) {
            return 'Could not read the safety policies';
        }
        $policy = $protection->getValue();

        return $policy === null ? null : FileReport::protectedBy($policy->policyName)->summary;
    }

    /**
     * What a file of a ring that cannot trade names reports: a deferral while another program has one
     * of them open, so a later run takes them all, and `$skip` otherwise.
     *
     * @return Result<ProcessOutcome>
     */
    protected function stoppedRing(TaskRunFile $taskRunFile, RingStop $stop, TaskSkip $skip): Result
    {
        if ($stop->inUse === null) {
            return ItemResult::skippedReason($skip);
        }
        $this->itemFileUseVerdict = $stop->path === $taskRunFile->getRealPath() ? $stop->inUse : FileUseVerdict::inUse(
            $stop->inUse->source,
            'it trades names with "' . basename($stop->path) . '": ' . $stop->inUse->reason,
            $stop->inUse->cause,
            $stop->inUse->connectionType,
        );

        return Result::fileInUseNoOp('Skipping the trade of names of "' . LogText::path($taskRunFile->getRealPath()) . '": ' . $this->itemFileUseVerdict->describe() . '.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Claims a folder the task is about to move and every file below it, so no other run changes a
     * file while the folder moves. The caller moves the folder only when {@see FolderClaim::isHeld()}
     * says so, and releases the claim with {@see releaseFolder()} in a `finally`, once the move
     * is done and not only asked for.
     *
     * A run waits for the files another run has in work, up to `tasks.file_lock_timeout_seconds`,
     * and `$waits` false asks once. A dry run and a run with no job have nothing to claim.
     *
     * @param \Closure(): list<string> $filesBelow Lists the files below the folder now.
     * @return Result<FolderClaim>
     */
    protected function claimFolder(string $folder, \Closure $filesBelow, bool $waits = true): Result
    {
        $claim = $this->runOptions->isDryRun() ? null : $this->currentBatch?->getFileMutationClaim();
        if ($claim === null) {
            return Result::successWithObject(FolderClaim::held([]), 'Nothing to claim the folder for.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $claim->acquireFolder($folder, $filesBelow, $waits ? $this->config->settingInt('tasks.file_lock_timeout_seconds') : 0)
            ->log($this->resultHandler, __METHOD__);
    }

    protected function releaseFolder(FolderClaim $claim): void
    {
        $this->currentBatch?->getFileMutationClaim()?->releaseFolder($claim->held);
    }

    /**
     * A no-op naming the policy when one protects any of these files now, and a failure when
     * the policies cannot be read.
     *
     * @param list<string> $paths
     * @return Result<ProcessOutcome|null>
     */
    private function refuseProtected(array $paths): Result
    {
        $policies = $this->currentBatch?->getTitleTagPolicies();
        if ($policies === null) {
            return Result::success('No safety policies outside a task run.', LogLevel::Debug);
        }
        foreach ($paths as $path) {
            $protection = $policies->protectionOf($path, $this->titleTagRunEffect())->log($this->resultHandler, __METHOD__);
            if ($protection->isFailure()) {
                return Result::databaseFailure('Could not read the safety policies')->withCause($protection);
            }
            $this->itemProtection = $protection->getValue();
            if ($this->itemProtection !== null) {
                return Result::noOp(sprintf('Skipping the change to "%s": the safety policy "%s" protects it.', LogText::path($path), LogText::name($this->itemProtection->policyName)))
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('No safety policy protects the file.', LogLevel::Debug);
    }

    /**
     * The outcome of a file whose folder the task would move whole, when a safety policy
     * protects anything in that folder now, or null. A dry run is judged as one.
     *
     * @return Result<ProcessOutcome|null>
     */
    protected function folderRefusal(string $folder): Result
    {
        $policies = $this->currentBatch?->getTitleTagPolicies();
        if ($policies === null) {
            return Result::success('No safety policies outside a task run.', LogLevel::Debug);
        }
        $protection = $policies->protectionOfFolder($folder, $this->titleTagRunEffect())->log($this->resultHandler, __METHOD__);
        if ($protection->isFailure()) {
            return $protection;
        }
        $named = $protection->getValue();

        return $named === null
            ? Result::success('No safety policy protects the folder.', LogLevel::Debug)
            : Result::successWithObject(ProcessOutcome::skippedProtected($named->policyName), '', LogLevel::Debug);
    }

    /** What this run does to the files it is given, as the safety policies judge it. */
    private function titleTagRunEffect(): TitleTagRunEffect
    {
        return new TitleTagRunEffect(
            changesFiles: $this->taskWritesFiles() && $this->taskMutatesFiles(),
            removesFiles: $this->taskRemovesFiles(),
            dryRun      : $this->runOptions->isDryRun(),
        );
    }

    /**
     * The skip to return when a safety policy keeps one of these files from being replaced, or
     * null. A task that writes over a name another file holds asks it first.
     *
     * @param list<string> $paths
     * @return Result<ProcessOutcome|null>
     */
    protected function replacementRefusal(array $paths): Result
    {
        $policies = $this->currentBatch?->getTitleTagPolicies();
        if ($policies === null) {
            return Result::success('No safety policies outside a task run.', LogLevel::Debug);
        }
        foreach ($paths as $path) {
            $protection = $policies->protectionFromReplacement($path)->log($this->resultHandler, __METHOD__);
            if ($protection->isFailure()) {
                return $protection;
            }
            $named = $protection->getValue();
            if ($named !== null) {
                return Result::successWithObject(ProcessOutcome::skippedProtected($named->policyName), '', LogLevel::Debug);
            }
        }

        return Result::success('No safety policy protects a replaced file.', LogLevel::Debug);
    }

    /**
     * The first in-use verdict for the file or one it moves with, or null when none is in use.
     * A verdict for another file names that file, because the deferral is reported on this one.
     *
     * @param list<string> $alsoChanges
     */
    private static function firstInUse(FileUseInspector $inspector, string $path, array $alsoChanges): ?FileUseVerdict
    {
        foreach ([$path, ...$alsoChanges] as $inspected) {
            $verdict = $inspector->inspect($inspected);
            if (!$verdict->isInUse()) {
                continue;
            }
            if ($inspected === $path) {
                return $verdict;
            }

            return FileUseVerdict::inUse(
                $verdict->source,
                '"' . basename($inspected) . '" changes with it: ' . $verdict->reason,
                $verdict->cause,
                $verdict->connectionType,
            );
        }

        return null;
    }

    /**
     * The reason this item may not be written, or null when it may be.
     *
     * A task that writes none of the user's files is never asked, which is what keeps every
     * finder, analyzer and report running while access is read only. A dry run is not asked
     * either: it writes nothing, so reporting what a real run would do is still true and
     * still useful, and the real run is refused at its own launch. The item's folder is judged
     * where it lands, so a linked folder into a read-only library is skipped too.
     *
     * See docs/LIBRARY_ACCESS.md "The three layers".
     */
    private function readOnlyRefusal(TaskRunFile $taskRunFile, BatchContext $batch): ?string
    {
        return $this->readOnlyRefusalAt($taskRunFile->getRealPath(), $batch);
    }

    private function readOnlyRefusalAt(string $path, ?BatchContext $batch): ?string
    {
        if (!$this->taskWritesFiles() || $this->runOptions->isDryRun()) {
            return null;
        }

        $policy = $batch?->getWritePolicy();
        if ($policy === null || $path === '') {
            return null;
        }

        $verdict = $policy->placementVerdictFor($path);

        return $verdict->isRefused() ? $verdict->message : null;
    }

    /**
     * Whether this task writes the user's files, read from its own {@see Task} attribute
     * and cached. It defaults to true when the attribute is absent, which is the same
     * fail-closed direction {@see \App\Tasks\Execution\Models\TaskDefinition} takes.
     */
    private function taskWritesFiles(): bool
    {
        if ($this->writesFilesCache !== null) {
            return $this->writesFilesCache;
        }

        $attributes = (new \ReflectionClass(static::class))->getAttributes(Task::class);
        $instance = $attributes === [] ? null : $attributes[0]->newInstance();
        $this->writesFilesCache = $instance instanceof Task ? $instance->writesFiles : true;

        return $this->writesFilesCache;
    }

    /** Whether this task takes its files out of the library, read from its own {@see Task} attribute. */
    private function taskRemovesFiles(): bool
    {
        $attributes = (new \ReflectionClass(static::class))->getAttributes(Task::class);
        $instance = $attributes === [] ? null : $attributes[0]->newInstance();

        return $instance instanceof Task && $instance->removesFiles;
    }

    /**
     * Whether this run holds each verified output for Accept or Reject in Staged Files: a
     * live run of a task that declares `stagesOutput`, with Finished Output set to Always Wait.
     */
    protected function holdsOutput(): bool
    {
        return $this->taskStagesOutput() && $this->finishedOutput() === FinishedOutput::AlwaysWait && !$this->runOptions->isDryRun();
    }

    /**
     * Whether this run holds an output the task is unsure of in Staged Files and installs the
     * rest: a live run of a task that declares `stagesOutput`, with Finished Output set to Wait
     * When Unsure. The task decides what it is unsure of by its own measure, which its manual
     * page gives, and holds such an output with {@see ProcessOutcome::needingALook()} and the
     * sentence that says why. A task with no measure of its own installs every output.
     */
    protected function waitsWhenUnsure(): bool
    {
        return $this->taskStagesOutput() && $this->finishedOutput() === FinishedOutput::WaitWhenUnsure && !$this->runOptions->isDryRun();
    }

    /**
     * Holds the output of `$taskRunFile` in Staged Files when this run waits when unsure and
     * `$unsure` says why the task is unsure of it, and returns the review reason the outcome
     * carries through {@see ProcessOutcome::needingALook()}, or null when the output installs.
     * Call it before the install, because the installer reads the hold.
     *
     * @param string|null $unsure what the task is unsure of, a clause such as "no break was
     *        found for the cut at 1:40", or null when it is sure
     * @param string $waits what waits, such as "the converted file waits"
     */
    protected function holdWhenUnsure(TaskRunFile $taskRunFile, ?string $unsure, string $waits): ?string
    {
        if ($unsure === null || $unsure === '' || !$this->waitsWhenUnsure()) {
            return null;
        }
        $taskRunFile->setHoldsOutput(true);

        return WaitWhenUnsureSentence::of($unsure, $waits);
    }

    /** The run's Finished Output, read as its stored value so a value that names no choice reads as Install. */
    private function finishedOutput(): FinishedOutput
    {
        return FinishedOutput::fromStored($this->runOptions->getFinishedOutputValue()) ?? FinishedOutput::registered();
    }

    /**
     * Whether this task can hold its output in Staged Files, read from its own {@see Task}
     * attribute and cached. It defaults to false, which installs the output as before.
     */
    private function taskStagesOutput(): bool
    {
        if ($this->stagesOutputCache !== null) {
            return $this->stagesOutputCache;
        }

        $attributes = (new \ReflectionClass(static::class))->getAttributes(Task::class);
        $instance = $attributes === [] ? null : $attributes[0]->newInstance();
        $this->stagesOutputCache = $instance instanceof Task && $instance->stagesOutput;

        return $this->stagesOutputCache;
    }

    /**
     * Whether this task edits or renames the file in place, read from its own {@see Task}
     * attribute and cached. A mutating task takes a per-file lock so two never touch the
     * same file at once, and a file-safe task skips locking. It defaults to true when the
     * attribute is absent, so the guard fails closed.
     */
    private function taskMutatesFiles(): bool
    {
        if ($this->mutatesFilesCache !== null) {
            return $this->mutatesFilesCache;
        }

        $attributes = (new \ReflectionClass(static::class))->getAttributes(Task::class);
        $instance = $attributes === [] ? null : $attributes[0]->newInstance();
        $this->mutatesFilesCache = $instance instanceof Task ? $instance->mutatesFiles : true;

        return $this->mutatesFilesCache;
    }

    /**
     * Runs after every file, and the default does nothing. A task overrides it to delete the
     * file's temporary files and to reset the processors it shares with later tasks.
     */
    public function processItemCleanup(TaskRunFile $taskRunFile): void {}

    /** @return Result<ProcessOutcome> */
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::noOp();
    }

    /** Returns the current batch's claim backend for additional file mutations. */
    protected function getFileMutationClaim(): ?FileMutationClaim
    {
        return $this->currentBatch?->getFileMutationClaim();
    }

    /** Returns the check of whether another program uses a file, or null outside a batch or a run without one. */
    protected function getFileUseInspector(): ?FileUseInspector
    {
        return $this->currentBatch?->getFileUseInspector();
    }

    /** Returns the current batch's result sink, or null outside a batch or a job-less run. */
    protected function getResultRecorder(): ?TaskResultRecorder
    {
        return $this->currentBatch?->getResultRecorder();
    }

    /**
     * The run's clocks and its Stop, for a task whose own work on one file runs long without an
     * external command, so it can end that work when the run is stopped or a time limit passes.
     * It is null outside a batch, as when a test calls processItem() directly.
     */
    protected function currentDeadline(): ?TaskDeadline
    {
        return $this->currentBatch?->getDeadline();
    }

    /** The batch that runs, or null for an item processed outside one. */
    protected function batchInWork(): ?BatchContext
    {
        return $this->currentBatch;
    }

    protected function getCurrentBatchContext(): BatchContext
    {
        if ($this->currentBatch === null) {
            // @phpstan-ignore-next-line (a developer error, called outside processBatch())
            throw new \LogicException('Batch context is not available outside processBatch().');
        }

        return $this->currentBatch;
    }

    /**
     * Transfer options that narrate this file's copy on the job row while it happens.
     *
     * They exist for the transfers that can take minutes: a move or import across drives, a
     * trash hop to another disk. A same-drive rename never calls the callback, and neither
     * does a copy that finishes inside
     * {@see \App\Config\SettingsRegistry::TRANSFER_PROGRESS_AFTER_SECONDS}. After that the
     * engine reports at most every
     * {@see \App\Config\SettingsRegistry::TRANSFER_PROGRESS_MIN_INTERVAL_SECONDS}, so
     * passing this costs nothing on the fast path and is what shows progress on the slow
     * one.
     *
     * `$preserveMtime` is for a transfer that relocates a file rather than replacing it: a
     * move, a copy, an import. {@see \App\Library\Scanner\FileChangeClassifier} calls
     * a file unchanged only when its size and its mtime both still match the row, so a
     * cross-device move that let the mtime become the current time would re-enrich every
     * file it moved on the next scan, mediainfo included. It is not for an install: a new
     * version is a new file, and dating it to the old one would hide the change from the
     * scanner that has to notice it.
     */
    protected function transferOptions(
        string $label,
        string $filePath,
        bool   $preserveMtime = false,
    ): TransferOptions {
        $progress = $this->transferProgressCallback($filePath);

        return new TransferOptions(
            preserveMtime: $preserveMtime,
            progress: static function (int $bytesDone, int $bytesTotal) use ($progress, $label): void {
                $progress($label, $bytesDone, $bytesTotal);
            },
            label: $label,
        );
    }

    /**
     * Forwards a file's transfer hops to the current batch listener.
     * @return \Closure(string $label, int $bytesDone, int $bytesTotal): void
     */
    private function transferProgressCallback(string $filePath): \Closure
    {
        // Not getCurrentBatchContext(), which throws outside processBatch(). processItem()
        // is a public entry point that a test and the single-item path drive directly, and
        // a task must not refuse to move a file because nothing is listening to its
        // progress. No batch means no listener, and so a silent transfer, which is what a
        // run without live updates asked for.
        $listener = $this->currentBatch?->getProgressListener() ?? new NullBatchProgressListener();

        return static function (string $label, int $bytesDone, int $bytesTotal) use ($listener, $filePath): void {
            $listener->onFileTransferProgress($filePath, $bytesDone, $bytesTotal, $label);
        };
    }

    protected function beforeBatch(BatchContext $batch): void {}

    protected function afterBatch(BatchContext $batch): void {}

    protected function beforeItem(TaskRunFile $taskRunFile, BatchContext $batch): void {}

    protected function afterItemSuccess(TaskRunFile $taskRunFile, BatchContext $batch): void {}

    protected function afterItem(TaskRunFile $taskRunFile, BatchContext $batch): void {}

    protected function shouldProcessItem(TaskRunFile $taskRunFile, BatchContext $batch): bool
    {
        return true;
    }

    protected function onSkippedItem(TaskRunFile $taskRunFile, BatchContext $batch): void
    {
        $batch->setOutcome($taskRunFile, ProcessOutcome::skipped());
    }

    /**
     * @throws Throwable
     */
    protected function handleItemException(Throwable $e, TaskRunFile $taskRunFile, BatchContext $batch): void
    {
        if ($e instanceof AbstractException) {
            $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::summary($e->getMessage())));
            return;
        }
        // @phpstan-ignore-next-line (re-throw unhandled exception type)
        throw $e;
    }


    /**
     * Store a group-level aggregate result for the current job, called from beforeBatch().
     * Returns the group row id, for linking files to it, or 0 when the run has no result
     * recorder or the write failed.
     *
     * @param array<string, mixed> $values
     */
    protected function recordGroupResult(string $groupKey, ?string $label, array $values): int
    {
        $recorder = $this->getCurrentBatchContext()->getResultRecorder();
        if ($recorder === null) {
            $this->logger->debug('recordGroupResult: no result recorder. Recording is skipped.', LogCategory::forClass(self::class));
            return 0;
        }

        // Snapshot the task's declared attribute result columns on first record. It is a
        // no-op for a task that declares none, such as the generic Find task, which
        // declares its dynamic columns through recordResultColumns().
        $recorder->declareColumns($this->taskAttributeResultColumns());

        return $recorder->recordGroup($groupKey, $label, $values);
    }

    /**
     * Declare this run's result columns explicitly, for a task whose columns are dynamic
     * rather than knowable from the static #[Task] attribute. The generic Find task is one:
     * its columns are the active filter preset's print fields. Write-once per run, and safe
     * to call repeatedly.
     *
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $columns
     */
    protected function recordResultColumns(array $columns): void
    {
        $recorder = $this->getCurrentBatchContext()->getResultRecorder();
        $recorder?->declareColumns($columns);
    }

    /**
     * Read the task's #[Task] resultColumns attribute, cached. Empty when the task declares
     * none.
     *
     * @return array<int, array{key: string, label: string, type: string, scope: string}>
     */
    private function taskAttributeResultColumns(): array
    {
        if ($this->resultColumnsCache !== null) {
            return $this->resultColumnsCache;
        }

        $attributes = (new \ReflectionClass(static::class))->getAttributes(Task::class);
        $instance = $attributes === [] ? null : $attributes[0]->newInstance();
        $this->resultColumnsCache = $instance instanceof Task ? $instance->resultColumns : [];

        return $this->resultColumnsCache;
    }

    /**
     * Link a media file to its result group with optional per-file values, called from
     * processItem() for every item in a flagged group. A no-op when the run has no result
     * recorder.
     *
     * @param array<string, mixed> $fileValues
     */
    protected function recordFileResult(TaskRunFile $item, ?int $groupId, array $fileValues = []): void
    {
        $recorder = $this->getCurrentBatchContext()->getResultRecorder();
        if ($recorder === null) {
            return;
        }

        $mediaFileId = $item->getMediaFileId();
        if ($mediaFileId === null || $mediaFileId < 1) {
            return;
        }

        // Snapshot the task's declared attribute result columns on first record.
        $recorder->declareColumns($this->taskAttributeResultColumns());

        $recorder->recordFile($mediaFileId, $groupId, $fileValues);
    }

    /**
     * Give the season or title `$item` belongs to the task's report for the whole unit, which the
     * unit's row in the task monitor shows above its files, as "Asked Sonarr to rename the title
     * folder". A run that reports by file has no unit row, and the call does nothing. Each file
     * keeps its own outcome and report. A task's own values for a unit land on the unit's row
     * through {@see recordGroupResult()}, whose key for a season or title batch is the unit's, the
     * title folder and the season joined by `|`.
     */
    protected function reportUnit(TaskRunFile $item, FileReport|TaskSkip $report): void
    {
        $original = $item->getItemDataValue('__originalPath');
        $this->currentBatch?->getUnitTracker()->report(
            is_string($original) && $original !== '' ? $original : $item->getRealPath(),
            $report instanceof TaskSkip ? $report->report() : $report,
        );
    }

    /**
     * Whether the task's own query selected this run's files, so a per-file check in PHP
     * repeats the SQL prefilter. A query-mode default counts, and explicit targets do not.
     */
    protected function shouldSkipFiltering(): bool
    {
        return SearchMode::filesComeFromQuery($this->runOptions, $this);
    }

    /**
     * Whether beforeBatch() already gave the file its result, which carries a resolution, an effect
     * or a report beyond the bare evaluated default, so nothing after it overwrites it.
     */
    private static function isSettled(?ProcessOutcome $outcome): bool
    {
        return $outcome !== null && (!$outcome->isEvaluated() || $outcome->hasEffect() || $outcome->needsUpdate || $outcome->report !== null);
    }

    /**
     * Store the processing outcome on the BatchContext: the ProcessOutcome payload from a
     * successful Result, or a neutral evaluated outcome when the Result carries none. A
     * task that changes something must return an explicit `ProcessOutcome::changed()`. An
     * install that shortened the file's name adds both names to the report, and a changed file's
     * report lists the subtitle tracks the run's muxes wrote into its video.
     *
     * @param Result<mixed> $processResult
     */
    private function storeItemOutcome(TaskRunFile $taskRunFile, BatchContext $batch, Result $processResult): void
    {
        if (self::isSettled($batch->getOutcome($taskRunFile))) {
            return;
        }
        if ($processResult->isSuccess()) {
            $value = $processResult->getValue();
            if ($value instanceof ProcessOutcome) {
                $batch->setOutcome($taskRunFile, ShortenedNameReport::annotate(
                    WrittenSubtitleTracksReport::annotate($value, $taskRunFile->writtenSubtitleTracks()),
                    $taskRunFile->getReplacement(),
                ));
                return;
            }
        }
        $batch->setOutcome($taskRunFile, ProcessOutcome::evaluated());
    }
}

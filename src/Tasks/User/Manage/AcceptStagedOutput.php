<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Core\Files\FileStamp;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\Streaming\HlsSessionStopper;
use App\Streaming\HlsSubject;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Plans\AcceptStagedOutputEntry;
use App\Tasks\Plans\AcceptStagedOutputPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\SplitOriginalInTrash;
use App\Tasks\Staging\StagedDecisionReport;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedInstallPreparer;
use App\Tasks\Staging\StagedInstallRefusal;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagingTaskTrashFolder;
use App\Tasks\SubtitleChecks\TaskSubtitleCheckFollower;

/**
 * Installs staged outputs the user accepted in Staged Files.
 *
 * It is plan-driven and hidden from the Task Picker, and one run covers the accepted rows of
 * one staging run, whose Servarr and media server choices it was launched with. Each file is
 * the original still in the library. The run checks the original is as it was at staging,
 * installs through the same {@see StagedOutputInstaller} a live run uses, then deletes the
 * staged row and resolves the staging run's file to changed. A replacement also writes the
 * original task's `task_processed_files` row, which a split never has, and the same row for the
 * file the replacement put in the library when that task declares `outputIsProcessed`, as Remux
 * does. The engine does the rest of the post-install work from the outcome, as it does for any task.
 */
#[Task(
    key                  : '484d8c6c',
    label                : 'Accept Staged Output',
    writesFiles          : true,
    schedulable          : Schedulable::NeedsAPlan,
    description          : 'Staged output accepted in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ' is installed.',
    changeVerb           : 'accepted',
    icon                 : 'fa-stamp',
    category             : 'manage',
    defaults             : ['include_extensions' => []],
    planClass            : AcceptStagedOutputPlan::class,
    requiresPlan         : true,
    showInTaskPicker     : false,
    // The plan is the input, so the master filters do not apply. The push options do: the
    // run carries the staging run's choices, so a run that had media server pushes off
    // still has them off.
    sharedOptions        : false,
    acceptedSharedOptions: ['check_file_use', 'ask_connections_to_rescan'],
    movesFiles: true,
)]
class AcceptStagedOutput extends AbstractBatchProcessor implements RelocatesSourcesInterface
{
    #[SkipReason(when: 'The run\'s list of accepted outputs has no entry for the file, as when the original was moved or renamed after *Accept*.', blocked: true)]
    private const string NO_PLAN_ENTRY = 'No plan entry for this file';

    #[SkipReason(when: 'The output was accepted or rejected in *Staged Files*, or by another run, before this run reached it.')]
    private const string ALREADY_DECIDED = 'This output was already accepted or rejected';

    /**
     * The installed replacements whose output the staging task marks as processed, keyed by the
     * item's object id, so {@see afterItemSuccess()} marks the output once the library has its row.
     *
     * @var array<int, StagedOutput>
     */
    private array $outputsToMark = [];

    public function __construct(
        Config                                      $config,
        LoggerInterface                             $logger,
        ResultHandler                               $resultHandler,
        private readonly TaskPlanRegistry           $taskPlanRegistry,
        private readonly StagedOutputRepository     $stagedOutputs,
        private readonly StagedOutputInstaller      $installer,
        private readonly TaskJobLifecycleRepository $jobLifecycle,
        private readonly StagedOutputNotifier       $notifier,
        private readonly TaskRegistry               $taskRegistry,
        private readonly HlsSessionStopper          $playback,
        private readonly StagedInstallPreparer      $preparer,
        private readonly RuntimeProcessContext      $runtimeProcessContext,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Where the original is now, when a run that installed its output stopped after the original
     * left its folder. A join's part 1 is then at the joined file, which takes part 1's place, and
     * a split's original is at its trash path. The engine then takes the item as that file under
     * the original's path, so Accept finishes the install and books it on the original's own row.
     * See docs/FILE_RESTORE.md "A join stopped while it installs" and "A split stopped while it
     * installs".
     */
    #[\Override]
    public function relocatedSource(string $path): ?string
    {
        $entry = $this->taskPlanRegistry->entryForPath($path);
        if (!$entry instanceof AcceptStagedOutputEntry) {
            return null;
        }
        $staged = $this->stagedOutputs->find($entry->stagedId)->log($this->resultHandler, __METHOD__);
        $row = $staged->isSuccess() ? $staged->getValue() : null;

        return $row instanceof StagedOutput ? (self::joinedInPlaceOf($row) ?? self::splitOriginalInTrashOf($row)) : null;
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $entry = $this->taskPlanRegistry->entryForPath($taskRunFile->getRealPath());
        if (!$entry instanceof AcceptStagedOutputEntry) {
            return $this->skippedWith(TaskSkip::of(self::NO_PLAN_ENTRY));
        }

        $stagedResult = $this->stagedOutputs->find($entry->stagedId)->log($this->resultHandler, __METHOD__);
        if ($stagedResult->isFailure()) {
            return Result::databaseFailure('Could not read the staged output')->withCause($stagedResult);
        }
        $staged = $stagedResult->getValue();
        if (!$staged instanceof StagedOutput) {
            return $this->skippedWith(TaskSkip::of(self::ALREADY_DECIDED));
        }

        if (!$this->runOptions->isDryRun()) {
            $this->installer->forgetFormerNames($staged->files);
        }
        if (!$this->originalIsUnchanged($staged)) {
            return Result::logicFailure('The original changed after its output was staged. Reject the output and run the task again.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would install the staged output')),
                'Would install the staged output.',
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // The later parts of a join leave with the original, so one that is playing defers it.
        $claim = $this->claimFileForMutation($taskRunFile, array_values(array_filter(
            array_map(static fn(StagedFile $file): string => $file->role === StagedFileRole::Archive ? $file->tempPath : '', $staged->files),
            static fn(string $path): bool => $path !== '' && !PathNormalizer::equalsOnDisk($path, $taskRunFile->getRealPath()),
        )));
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // A Staged Files player opened since Accept may be converting an output, and the
        // conversion must not outlive it or hold it open while it moves.
        $playing = [];
        foreach ($staged->files as $index => $file) {
            if ($file->role->holdsTemp()) {
                $playing[] = HlsSubject::stagedOutputKey($staged->id, $index);
            }
        }
        $this->playback->stopSubjects($playing);

        // The row names every file the install moves before the first move, so a run that stops
        // partway leaves a row that Accept and Reject can still finish or put back. The files go
        // to the trash folder of the task that staged the output, as they would have in that
        // task's own run with Finished Output set to Install.
        $trashFolder = StagingTaskTrashFolder::of($this->taskRegistry, $staged->taskKey)->name;
        $prepared = $this->runtimeProcessContext->actingFor(
            $trashFolder,
            fn(): Result => $this->preparer->prepare($staged->files, $taskRunFile),
        )->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return Result::fileSystemFailure('Could not list the files the install moves')->withCause($prepared);
        }
        $files = $prepared->getValue();
        if (StagedOutput::filesToJson($files) !== StagedOutput::filesToJson($staged->files)) {
            $written = $this->stagedOutputs->replaceFiles($staged->id, $files)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return Result::databaseFailure('Could not write the files the install moves to the staged row')->withCause($written);
            }
        }

        $installed = $this->runtimeProcessContext->actingFor(
            $trashFolder,
            fn(): Result => $this->installer->install($files, $taskRunFile),
        )->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            // The row stays, so the output can be accepted again. One with no output left stops
            // the task from making another until it is rejected.
            $gone = array_any($files, static fn(StagedFile $file): bool => $file->role->replaces()
                && !is_file(WindowsLongPath::forPhp($file->tempPath)) && !is_file(WindowsLongPath::forPhp($file->finalPath)));
            if ($gone) {
                return Result::fileSystemFailure("The staged output is gone\nReject it and run the task again.")->withCause($installed);
            }

            return self::installRefusal($installed);
        }

        $this->stagedOutputs->delete($staged->id)->log($this->resultHandler, __METHOD__);
        // The subtitle checks of the installed file follow the task that made it.
        $maker = $this->taskRegistry->get($staged->taskKey);
        if ($maker !== null) {
            $taskRunFile->setItemDataValue(TaskSubtitleCheckFollower::MADE_BY_ITEM_KEY, $maker->getClassName());
        }
        foreach ($staged->files as $file) {
            if ($file->addedSubtitles !== []) {
                EmbeddedTrackFacts::of($taskRunFile)->withAdded($file->addedSubtitles)->recordOn($taskRunFile);
            }
            foreach ($file->embeddedFiles as $embedded) {
                EmbeddedTrackFacts::of($taskRunFile)->withSidecar($embedded)->recordOn($taskRunFile);
            }
        }
        if ($staged->replaces()) {
            // The live run would have written this row at its install, so Skip processed
            // passes over the file on the task's next run.
            $this->stagedOutputs->recordAccepted($staged->taskKey, $staged->mediaFileId, $staged->jobId)
                ->log($this->resultHandler, __METHOD__);
            if ($this->stagingTaskMarksItsOutput($staged->taskKey)) {
                $this->outputsToMark[spl_object_id($taskRunFile)] = $staged;
            }
        }
        $this->notifier->changed([$staged->id]);
        $this->jobLifecycle->updateJobFileStatus(
            $staged->jobId,
            $staged->mediaFileId,
            'evaluated',
            null,
            JobFileEffect::Changed,
            StagedDecisionReport::withInstallNotes(StagedDecisionReport::accepted($staged->report), $installed->getValue())->toJson(),
        )->log($this->resultHandler, __METHOD__);

        return Result::successWithObject($installed->getValue()->withReport(
            StagedDecisionReport::withInstallNotes(StagedDecisionReport::installed($staged->report), $installed->getValue()),
        ));
    }

    /**
     * Marks the file an accepted replacement put in the library as processed for the staging
     * task, which a live run of that task with Finished Output set to Install does at its install. The
     * library gives that file a row of its own, so the item's outputs are written first, and the
     * item then names the new row.
     */
    #[\Override]
    protected function afterItemSuccess(TaskRunFile $taskRunFile, BatchContext $batch): void
    {
        $staged = $this->outputsToMark[spl_object_id($taskRunFile)] ?? null;
        unset($this->outputsToMark[spl_object_id($taskRunFile)]);
        if ($staged === null || !($batch->getOutcome($taskRunFile)->changed ?? false)) {
            return;
        }
        $batch->reconcileItem($taskRunFile);
        $outputId = $taskRunFile->getMediaFileId();
        if ($outputId !== null && $outputId !== $staged->mediaFileId) {
            $this->stagedOutputs->recordAccepted($staged->taskKey, $outputId, $staged->jobId)
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /** Whether the task that staged the output declares {@see Task::$outputIsProcessed}. */
    private function stagingTaskMarksItsOutput(string $taskKey): bool
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null || !class_exists($definition->getClassName())) {
            return false;
        }
        $attributes = (new \ReflectionClass($definition->getClassName()))->getAttributes(Task::class);

        return $attributes !== [] && $attributes[0]->newInstance()->outputIsProcessed;
    }

    /**
     * The failure of an install the installer refused or could not finish, whose first line says
     * why, which the Tasks page row shows, and whose cause is the installer's own sentence, which
     * names the file and shows in the file's details and in View Log. The first line names no file,
     * because the failures box groups a run's files by it.
     *
     * @param Result<mixed> $installed
     * @return Result<never>
     */
    private static function installRefusal(Result $installed): Result
    {
        return match ($installed->getFailureReason()) {
            StagedInstallRefusal::NameTaken => Result::logicFailure('A file took a name the output goes to after the output was staged. Reject the output and run the task again.')->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
            StagedInstallRefusal::FileGone => Result::logicFailure(NameMark::fromStars('A file that *Accept* moves is no longer there. Reject the output and run the task again.'))->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
            StagedInstallRefusal::FileChanged => Result::logicFailure(NameMark::fromStars('A file that *Accept* moves changed after the output was staged. Reject the output and run the task again.'))->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
            StagedInstallRefusal::SubtitlesNotCut => Result::logicFailure('A subtitle file of the original was not cut with it. Reject the output and run the task again.')->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
            StagedInstallRefusal::RowIncomplete => Result::logicFailure(NameMark::fromStars('The *Staged Files* row does not say where the first part goes. Reject the output and run the task again.'))->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
            StagedInstallRefusal::TrashRefused => Result::fileSystemFailure(NameMark::fromStars('The trash could not take a file that *Accept* moves there. The *Events* page says why.'))->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
            StagedInstallRefusal::NotMoved => Result::fileSystemFailure(NameMark::fromStars('A file could not be moved into place. The *Events* page says why.'))->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
            StagedInstallRefusal::PartlyPutBack => Result::fileSystemFailure(NameMark::fromStars('Part of the output could not be put back. Accept puts the rest in place, and *Reject* tries again to put it back.'))->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
            default => Result::fileSystemFailure('Could not install the staged output')->withCause($installed)->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /** @return Result<ProcessOutcome> */
    private function skippedWith(TaskSkip $reason): Result
    {
        return ItemResult::skipped($reason)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the original is still the file recorded at staging, or a join's part 1 or a split's
     * original that a stopped install already sent to the trash.
     */
    private function originalIsUnchanged(StagedOutput $staged): bool
    {
        return $staged->sourceStamp()->matches(FileStamp::of($staged->sourcePath))
            || self::joinedInPlaceOf($staged) !== null
            || self::splitOriginalInTrashIsUnchanged($staged);
    }

    /**
     * The trash path of a split's original, when a stopped install moved the original there: its
     * own path holds nothing and its trash path holds a file. Null for any other row, and for a
     * split whose original is still in its folder or gone from both places. Whether the file in the
     * trash is the original as the split read it is {@see splitOriginalInTrashIsUnchanged()}'s
     * question, so a file that is not still reaches the run and is refused with a reason.
     */
    private static function splitOriginalInTrashOf(StagedOutput $staged): ?string
    {
        $index = SplitOriginalInTrash::archiveIndexOf($staged);
        $original = $index === null ? null : $staged->files[$index];
        if ($original === null || file_exists(WindowsLongPath::forPhp($staged->sourcePath)) || !is_file(WindowsLongPath::forPhp($original->finalPath))) {
            return null;
        }

        return $original->finalPath;
    }

    /**
     * Whether a split's original that a stopped install moved to the trash is the file the split
     * read, by its size and modified time, because a move to the trash keeps a file's time, also
     * to another disk. Its identity is not asked, because a copy on another disk is another file.
     */
    private static function splitOriginalInTrashIsUnchanged(StagedOutput $staged): bool
    {
        $inTrash = self::splitOriginalInTrashOf($staged);

        return $inTrash !== null && $staged->sourceStamp()->matches(FileStamp::of($inTrash));
    }

    /**
     * The joined file at its name, when the row is a join whose part 1 a stopped install moved to
     * its trash path, which holds a file of part 1's size while part 1's own path holds nothing.
     * Null for any other row.
     */
    private static function joinedInPlaceOf(StagedOutput $staged): ?string
    {
        $joined = array_find($staged->files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Joined);
        $partOne = array_find($staged->files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::ReplacedPart);
        if ($joined === null || $partOne === null || file_exists(WindowsLongPath::forPhp($staged->sourcePath))
            || FileStamp::ofWithoutEdges($partOne->finalPath)?->size !== $staged->sourceSize || is_file(WindowsLongPath::forPhp($joined->tempPath))) {
            return null;
        }

        return is_file(WindowsLongPath::forPhp($joined->finalPath)) ? $joined->finalPath : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputRoom;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Files\WriteRefusal;
use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFailure;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Editing\SubtitleCueEditor;
use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFiles;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\ComparesPlannedFilesInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Contracts\TakesFilesOutsideLibrariesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\RefusesPlannedLineChoices;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;

/**
 * Writes the cues a person left in the Edit step of Edit Subtitles into each subtitle file, with
 * the original copied to the trash first, as Clean Subtitle Files and Fix Subtitle Files keep it.
 *
 * It runs only from a {@see SubtitleFilePlan} whose entries carry `cues`, the whole cue list of
 * the file as the person left it, so it cannot run on a schedule and is hidden from the Task
 * Picker. An entry whose file changed since the step read it is skipped, as in the other subtitle
 * tasks, so the edits never land on text the person did not see. {@see SubtitleCueEditor} writes
 * the bytes, in the original's encoding, byte order mark, and line endings, and a cue the person
 * left as it was is written as the format writes it.
 *
 * The install writes over the file where it stands and records the edit through
 * {@see FileInstaller::recordInPlaceEdit()}, as Fix Subtitle Files does and for the same reason:
 * a sidecar is named after its video, so its name stays, and a task that reports `changed` owes
 * the orchestrator a fact about what happened to the file.
 */
#[Task(
    key                  : '364c2758',
    label                : 'Edit Subtitle Files',
    writesFiles          : true,
    schedulable          : Schedulable::NeedsAPlan,
    stagesOutput         : true,
    stagedAdjustment     : new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'Its output is the cues a person edited by hand in the Edit step, which opens on a file as it is on disk and not on the cues of a staged run, so Open Editor would start the edits again from the original.',
    ]),
    description          : 'Subtitle files are written with the cues edited in ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ', and the originals are copied to the trash.',
    changeVerb           : 'edited',
    icon                 : 'fa-pen',
    category             : 'subtitles',
    defaults             : ['include_extensions' => ['srt', 'ass', 'ssa', 'vtt'], 'skip_processed' => false],
    mutatesFiles         : true,
    leavesDiscTreesWhole : true,
    planClass            : SubtitleFilePlan::class,
    requiresPlan         : true,
    // The plan is the input, so the file filters mean nothing here. The in-use check and the
    // request to rescan still do.
    sharedOptions        : false,
    acceptedSharedOptions: ['check_file_use', 'ask_connections_to_rescan'],
)]
class EditSubtitleFiles extends AbstractBatchProcessor implements ClosingNoteInterface, ComparesPlannedFilesInterface, RunStartProcessorInterface, ProvidesOwnFilesInterface, TakesFilesOutsideLibrariesInterface
{
    use StartsRunFromTitles;
    use SkipsFilesOffThePlan;
    use RefusesPlannedLineChoices;

    #[SkipReason(when: 'The *Edit Subtitles* plan holds the file but no cue list for it, or its cues are the cues the file holds.')]
    private const string NO_EDIT = 'No cue of the subtitle was edited';

    public function __construct(
        Config                                     $config,
        LoggerInterface                            $logger,
        ResultHandler                              $resultHandler,
        private readonly SubtitleFilePlanAdmission $planAdmission,
        private readonly SubtitleCueEditor         $cueEditor,
        private readonly FileInstaller             $fileInstaller,
        private readonly TrashPathProvider         $trashPathProvider,
        private readonly FileTransfer              $fileTransfer,
        private readonly OutputTempPathProvider    $outputTempPathProvider,
        private readonly HardLinkGuard             $hardLinkGuard,
        private readonly WaitingSubtitleFiles      $waitingFiles,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The files the Edit Subtitles plan names, in its order. They are given rather than walked,
     * because a subtitle file that waits in Staged Files is in the `.tmp` folder beside its video,
     * which a walk never enters, and the plan names only files the Edit step read.
     *
     * @return list<string>
     */
    #[\Override]
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        return array_values(array_filter($this->runOptions->getFiles(), static fn(mixed $path): bool => is_string($path) && $path !== ''));
    }

    #[\Override]
    public function settledOutcome(string $path): ?ProcessOutcome
    {
        return null;
    }

    /** Forgets the files the run before left because they changed. */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->forgetChangedFiles();
    }

    /** Names the files the run left because they changed after Edit Subtitles read them. */
    #[\Override]
    public function closingNote(): string
    {
        return $this->changedFilesNote();
    }

    /**
     * An SRT file that waits in Staged Files is taken where it waits, which a Custom Folder puts
     * outside every library, by the same check the launch and the reads of Edit Subtitles make.
     */
    #[\Override]
    public function takesFileOutsideLibraries(string $path): bool
    {
        return $this->waitingFiles->at($path) !== null;
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        // Every file call of this task suppresses its warning, because the worker and the
        // command line end the process on one.
        if (!is_file(WindowsLongPath::forPhp($realPath))) {
            return Result::fileNotFoundFailure("The subtitle is not a file\n" . LogText::path($realPath))->withCategory(LogChannel::SUBTITLE_PLAN)
                ->log($this->resultHandler, __METHOD__);
        }
        $refusal = $this->planAdmission->refusal($realPath);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $realPath, LogChannel::SUBTITLE_PLAN);
        }
        if ($this->planAdmission->carriesLineChoices($realPath)) {
            return $this->lineChoiceSkip($realPath, LogChannel::SUBTITLE_PLAN);
        }
        $cues = $this->planAdmission->editedCues($realPath);
        if ($cues === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_EDIT))->withCategory(LogChannel::SUBTITLE_PLAN);
        }

        $before = SubtitleBytes::load($realPath)->log($this->resultHandler, __METHOD__);
        if ($before->isFailure()) {
            return Result::fileSystemFailure('Could not read the subtitle')->withCause($before);
        }
        $written = $this->cueEditor->write($before->getValue(), $realPath, $cues)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::commandFailure('Could not write the edited cues')->withCause($written);
        }
        ['bytes' => $bytes, 'changed' => $changed] = $written->getValue();
        if (!$changed || $bytes === $before->getValue()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_EDIT))->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        // A cue with no text is written in no file, so the report does not count it.
        $count = count(array_filter($cues, static fn(EditedCue $cue): bool => $cue->hasText()));
        $report = static fn(bool $dryRun): FileReport => FileReport::summary(
            ($dryRun ? 'Would write ' : 'Wrote ') . CountFormatter::withNoun($count, 'cue as it was', 'cues as they were') . ' edited',
        );

        // A file that waits in Staged Files is new, so it takes the cues where it stands, with no
        // copy in the trash and nothing in File History, and keeps waiting for Accept.
        if ($this->waitingFiles->at($realPath) !== null) {
            return $this->writeWaiting($realPath, $bytes, $count);
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $changed = $this->changedOnceHeld($this->planAdmission, $realPath, LogChannel::SUBTITLE_PLAN);
        if ($changed !== null) {
            return $changed;
        }

        // The install writes over the subtitle where it stands, so the hard link policy runs
        // first. A staged copy replaces the file later and leaves its links alone.
        if (!$this->holdsOutput()) {
            $linked = $this->hardLinkGuard->beforeInPlaceEdit($taskRunFile, $this->runOptions->isDryRun())
                ->log($this->resultHandler, __METHOD__);
            if ($linked->isFileInUseNoOp()) {
                return HardLinkGuard::deferral($linked);
            }
            if ($linked->getFailureReason() instanceof WriteRefusal) {
                return HardLinkGuard::refusal($linked);
            }
            if ($linked->isFailure()) {
                return Result::fileSystemFailure('Could not give the hard-linked subtitle its own copy')->withCause($linked);
            }
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report(true))->build());
        }
        if (!$this->holdsOutput()) {
            $installed = $this->install($taskRunFile, $realPath, $bytes);
            if ($installed->isFailure()) {
                return Result::fileSystemFailure('Could not install the edited subtitle')->withCause($installed);
            }

            // The run's media manager and media server checkboxes decide whether this is sent.
            return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report(false))->build());
        }

        return $this->stage($realPath, $bytes, $report(false));
    }

    /**
     * Writes the edited cues into a subtitle file that waits in Staged Files, which stays waiting, so
     * Accept installs the corrected file.
     *
     * @return Result<ProcessOutcome>
     */
    private function writeWaiting(string $realPath, string $bytes, int $cues): Result
    {
        $verb = $this->runOptions->isDryRun() ? 'Would write ' : 'Wrote ';
        $report = FileReport::summary($verb . CountFormatter::withNoun($cues, 'cue as it was', 'cues as they were') . NameMark::fromStars(' edited into the file that waits in *Staged Files*'));
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build());
        }
        $written = $this->fileTransfer->replaceContents($realPath, $bytes, TransferOptions::labeled('edit-waiting-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Could not write the edited subtitle')->withCause($written);
        }

        // The library records no waiting file, so it is declared as a file it does not track.
        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile($realPath, OutputKind::AddUntracked))->report($report)->build());
    }

    /**
     * Writes the edited subtitle to a staged copy, which replaces the file when a person accepts it.
     *
     * @return Result<ProcessOutcome>
     */
    private function stage(string $realPath, string $bytes, FileReport $report): Result
    {
        $pathResult = $this->outputTempPathProvider->forSource($realPath, outputBytes: strlen($bytes))->log($this->resultHandler, __METHOD__);
        if ($pathResult->isFailure()) {
            return Result::fileSystemFailure('Could not stage the subtitle')->withCause($pathResult);
        }
        $tempPath = $pathResult->getValue();
        $written = $this->fileTransfer->writeFile($tempPath, $bytes, TransferOptions::labeled('stage-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->outputTempPathProvider->release($tempPath);

            return Result::fileSystemFailure('Could not write the staged subtitle')->withCause($written);
        }

        return Result::successWithObject(ProcessOutcome::staged(new StagedFile($tempPath, $realPath, StagedFileRole::InPlace))->withReport($report));
    }

    /**
     * Copies the original into the app's trash, then gives the file the edited text under its own
     * name, as {@see FixSubtitleFiles} installs a fixed subtitle.
     *
     * @return Result<mixed>
     */
    private function install(TaskRunFile $taskRunFile, string $realPath, string $bytes): Result
    {
        // A file that refuses the write is left as it is, and no copy of it goes to the trash.
        $opens = $this->fileTransfer->opensForRewrite($realPath, TransferOptions::labeled('edit-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($opens->isFailure()) {
            return Result::fileSystemFailure('Could not write the edited subtitle')->withCause($opens);
        }

        // A copy a stopped run left there with the same bytes and time is taken as this run's
        // own, so a run stopped between the copy and the swap leaves one copy and not two.
        // The room for the changed text and for the copy of the original is asked for before either is
        // written or a folder is made in the trash, so a full disk leaves the subtitle and the trash as
        // they were.
        $room = $this->fileTransfer->roomToReplaceContents($realPath, $bytes)->log($this->resultHandler, __METHOD__);
        if ($room->isFailure()) {
            return Result::fileSystemFailure('Could not write the edited subtitle')->withCause($room);
        }
        $trashFileResult = $this->trashPathProvider->getTrashVariantFileReusing($realPath, $realPath, 'ORIGINAL', TrashFolder::of(self::class), copy: OutputRoom::trashCopyOf($realPath));
        if ($trashFileResult->isFailure()) {
            return $trashFileResult->getFailureReason() === TrashFailure::NoRoom
                ? Result::fileSystemFailure('Could not write the edited subtitle')->withCause($trashFileResult->log($this->resultHandler, __METHOD__))
                : Result::fileSystemFailure('Could not archive the original subtitle')->withCause($trashFileResult)->log($this->resultHandler, __METHOD__);
        }
        $trashFile = $trashFileResult->getValue()->path;
        $archived = $trashFileResult->getValue()->alreadyThere
            ? Result::success()
            : $this->fileTransfer->copy($realPath, $trashFile, TransferOptions::labeled('trash-original-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($archived->isFailure()) {
            return Result::fileSystemFailure("Could not archive the original subtitle\n" . LogText::path($trashFile))
                ->withCause($archived)->withCategory(LogChannel::SUBTITLE_PLAN)->log($this->resultHandler, __METHOD__);
        }
        $taskRunFile->addTrashFile('original_subtitle', $this->trashPathProvider->toTrashRelative($trashFile), originalPath: $realPath);

        $written = $this->fileTransfer->replaceContents($realPath, $bytes, TransferOptions::labeled('edit-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Could not write the edited subtitle')->withCause($written);
        }
        $this->logger->info('"' . LogText::path($trashFile) . '"', ConsoleLabel::ORIGINAL_COPY);

        $recorded = $this->fileInstaller->recordInPlaceEdit($taskRunFile, $trashFile)->log($this->resultHandler, __METHOD__);
        if ($recorded->isFailure()) {
            return Result::fileSystemFailure('Could not record the edited subtitle')->withCause($recorded);
        }

        return Result::success();
    }
}

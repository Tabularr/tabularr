<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\ComparesPlannedFilesInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;
use DI\DependencyException;
use DI\NotFoundException;

/** @return Result<null> */
#[Task(
    key                       : '4b48ea81',
    label                     : 'Clean Subtitle Files',
    writesFiles               : true,
    schedulable               : Schedulable::Yes,
    triggerable               : Triggerable::Yes,
    description               : 'Ads and credits are removed from subtitle files, their text is corrected, and the originals are copied to the trash.',
    icon                      : 'fa-broom',
    category                  : 'subtitles',
    changeVerb                : 'cleaned',
    stagesOutput              : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'clean',
    ]),
    // A webhook burst from a Sonarr or Radarr import fires many Clean Subtitle Files runs for
    // different files at once, and they run concurrently up to parallelLimit. A same-path
    // request still serializes through the per-path queue in TaskHandler::launch, where it
    // is queued rather than dropped.
    allowDuplicateWhileRunning: true,
    defaults                  : [
        'include_extensions'          => ['srt', 'ass', 'ssa'],
        'skip_processed'        => false,
        'purge_threshold'       => SubtitleCleaningOptions::DEFAULT_PURGE_THRESHOLD,
        'ad_block_gap_seconds'  => SubtitleCleaningOptions::DEFAULT_AD_BLOCK_GAP_SECONDS,
        'opening_grace_seconds' => SubtitleCleaningOptions::DEFAULT_OPENING_GRACE_SECONDS,
        'cleaning_languages'          => SubtitleCleaningOptions::DEFAULT_LANGUAGES,
        ...SubtitleCleaningOptions::CORRECTION_DEFAULTS,
        ...SubtitleCleaningOptions::ADVERTISEMENT_DEFAULTS,
        ...SubtitleCleaningOptions::REGEX_CATEGORY_DEFAULTS,
    ],
    // Required Extensions was srt and ass before version 2, when the cleaner took SSA. A preset or
    // schedule saved before then holds srt and ass because the Run Task panel saves every value it
    // shows, so it takes SSA too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 2, 'value' => ['srt', 'ass'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    // Sonarr and Radarr expose the imported video path alone, which these subtitle
    // extensions reject. Opting into sidecar resolution expands a video target to its
    // adjacent .srt, .ass, and .ssa files, and include_extensions then selects them.
    resolvesSidecars          : true,
    // Edit Subtitles narrows a run to the files it previewed, with their Keep and Remove
    // choices. A run without a plan cleans every file its targets select.
    planClass                 : SubtitleFilePlan::class,
    optionsSchema             : [
        SubtitleCleaningTaskOption::FIELD,
        [
            'key'         => 'purge_threshold',
            'type'        => 'number',
            'label'       => 'Removal Score Threshold',
            'folded'      => true,
            'description' => 'A cue is deleted when its score reaches this many points: each removal pattern match scores 3, and each warning pattern match scores 1. A lower threshold removes more cues: at 2, two warning matches are enough. At 4 or more, one removal match alone no longer removes a cue.',
            'min'         => 1,
            'max'         => 9,
            'unit'        => 'points',
            'depends_on'  => SubtitleCleaningOptions::ADVERTISEMENTS,
        ],
        [
            'key'         => 'ad_block_gap_seconds',
            'type'        => 'number',
            'label'       => 'Adjacent Cue Removal Gap',
            'folded'      => true,
            'description' => 'A cue this close to a deleted one is deleted with it when it is the first or last cue, or sits between two deleted cues. 0 judges every cue on its own score.',
            'min'         => 0,
            'max'         => 10,
            // The step has to be fractional, or TaskHandler casts the field to an int and
            // 0.5 becomes 0. The registry-wide contract test cannot catch this one, because
            // it flags a fractional default and this default is 1.0.
            'step'        => 0.1,
            'unit'        => 'seconds',
            'depends_on'  => SubtitleCleaningOptions::ADVERTISEMENTS,
        ],
        [
            'key'         => 'opening_grace_seconds',
            'type'        => 'number',
            'label'       => 'Opening Ad Window',
            'folded'      => true,
            'description' => 'The first cue gets one point to start with when it begins within this many seconds of the start, because ads often open a file. 0 judges the first cue like any other.',
            'min'         => 0,
            'max'         => 60,
            'step'        => 0.1,
            'unit'        => 'seconds',
            'depends_on'  => SubtitleCleaningOptions::ADVERTISEMENTS,
        ],
        ...SubtitleCleaningTaskOption::CORRECTION_FIELDS,
        ...SubtitleCleaningTaskOption::REGEX_CATEGORY_FIELDS,
    ],
    mutatesFiles              : true,
    leavesDiscTreesWhole      : true,
    notice: [
        'message' => 'Selecting a video processes its matching subtitle files beside it. The video itself is unchanged.',
        'type' => 'info',
    ],
    searchTerms: ['watermark'],
)]
class CleanSubtitleFiles extends AbstractBatchProcessor implements ClosingNoteInterface, ComparesPlannedFilesInterface, RunStartProcessorInterface
{
    use StartsRunFromTitles;
    use SkipsFilesOffThePlan;

    #[SkipReason(when: 'The language its file name carries is outside *Subtitle Languages to Clean*. A name with no language tag reads as *Undetermined*.')]
    private const string OUTSIDE_LANGUAGES = '{language} is outside *Subtitle Languages to Clean*';

    #[SkipReason(when: 'Cleaning removes no cue and corrects no text, and the file is UTF-8 with its cues in order. A change only to line endings or the byte order mark does not count.')]
    private const string ALREADY_CLEAN = 'The subtitle is already clean';

    #[SkipReason(when: 'The file is empty, or its text has no cue, so there is nothing to clean.')]
    private const string NO_SUBTITLES = 'The file holds no subtitles';

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly TaskRunFileFactory  $taskRunFileFactory,
        private readonly SubtitlesWorkflow $subtitlesWorkflow,
        private readonly TaskRunOptions    $taskRunOptions,
        private readonly SubtitleFilePlanAdmission $planAdmission,
        private readonly SubtitleLanguageFromName $subtitleLanguage,
        private readonly OutputTempPathProvider $outputTempPathProvider,
        private readonly FileInstaller $fileInstaller,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Built per item rather than cached. This task is a long-lived singleton and the
     * options belong to the run rather than to the object.
     */
    private function cleaningOptions(): SubtitleCleaningOptions
    {
        // Edit Subtitles previews with the same mapping, so a preview and a run agree.
        return SubtitleCleaningOptions::fromValues($this->taskRunOptions->all());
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

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $refusal = $this->planAdmission->refusal($taskRunFile->getRealPath());
        if ($refusal !== null) {
            return $this->planSkip($refusal, $taskRunFile->getRealPath(), LogCategory::forClass(self::class));
        }

        // A file that cannot be read is left to the cleaner, which reports why.
        $noCue = SubtitleBytes::holdsNoCue($taskRunFile->getRealPath());
        if ($noCue->isSuccess() && $noCue->getValue()) {
            return ItemResult::skippedReason(TaskSkip::of(self::NO_SUBTITLES))->withCategory(LogCategory::forClass(self::class));
        }

        try {
            $subtitleFile = $this->taskRunFileFactory->createSubtitleFile($taskRunFile->getRealPath());
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure("Could not read the subtitle\n" . $e->getMessage());
        }

        // The cleaning decision lives inside the workflow, which may rewrite the subtitle
        // in place, so the claim comes before it is invoked. A dry run never claims,
        // because the helper is a no-op there.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $changed = $this->changedOnceHeld($this->planAdmission, $taskRunFile->getRealPath(), LogCategory::forClass(self::class));
        if ($changed !== null) {
            return $changed;
        }

        // An output that may wait in Staged Files is cleaned as a copy, and the file stays as it is
        // until the copy is accepted or the run knows it is sure of it.
        if ($this->holdsOutput() || $this->waitsWhenUnsure()) {
            return $this->cleanACopy($taskRunFile, $subtitleFile);
        }

        $cleanResult = $this->subtitlesWorkflow->cleanSubtitle(
            $taskRunFile,
            $subtitleFile,
            null,
            $this->cleaningOptions(),
            $this->planAdmission->lineOverrides($taskRunFile->getRealPath()),
            cueEdits: $this->planAdmission->holds($taskRunFile->getRealPath())->edits,
        )->log($this->resultHandler, __METHOD__);

        // This reads getStatus() rather than isFailure(), because the isFailure() assertion
        // narrows to never and PHPStan then reads the no-op branch below as impossible.
        if ($cleanResult->getStatus() === ResultStatus::Failure) {
            return Result::commandFailure('Could not clean the subtitle')->withCause($cleanResult);
        }

        // A no-op is an outcome rather than an error. The subtitle was already clean, or a
        // dry run proved it would be cleaned, or someone else holds the file. Collapsing
        // those into a failure makes every run over an already-clean library finish
        // `completed_with_errors` with one "Subtitle cleaning failed." per file. The no-op
        // is handed up verbatim, and processBatch reads its subtype and books it as
        // evaluated, would-change or deferred, as CleanEmbeddedSubtitles' branch does.
        //
        // A dry run that would clean is the exception: it reports what a real run would
        // remove, so it returns the would-change outcome itself.
        if ($cleanResult->isDryRunNoOp()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(SubtitleCleaningReport::of($subtitleFile, true))
                    ->build(),
                $cleanResult->getMessage(),
                LogLevel::Verbose,
            );
        }
        // A hard-linked subtitle the policy skips is deferred rather than reported clean.
        if ($cleanResult->isFileInUseNoOp()) {
            return HardLinkGuard::deferral($cleanResult);
        }
        if ($cleanResult->isNoOp()) {
            return $this->nothingToClean($subtitleFile, $cleanResult->getMessage());
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                // The run's media manager and media server checkboxes decide whether this is sent.
                ->markNeedsUpdate()
                ->report(SubtitleCleaningReport::of($subtitleFile, false))
                ->build(),
        );
    }

    /**
     * Cleans a copy of the subtitle and holds it in Staged Files, as Fix Subtitle Files does, when
     * Finished Output is Always Wait, or Wait When Unsure and the cleaner removed a cue at exactly
     * the Removal Score Threshold. A copy the run is sure of under Wait When Unsure is installed over
     * the subtitle at once, as Accept would install it, with the original kept in the trash.
     *
     * @return Result<mixed>
     */
    private function cleanACopy(TaskRunFile $taskRunFile, SubtitleFile $subtitleFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $pathResult = $this->outputTempPathProvider->forSource($realPath)->log($this->resultHandler, __METHOD__);
        if ($pathResult->isFailure()) {
            return Result::fileSystemFailure('Could not stage the subtitle')->withCause($pathResult);
        }
        $copyPath = $pathResult->getValue();
        $keepCopy = false;

        try {
            $cleaned = $this->subtitlesWorkflow->cleanSubtitleCopy(
                $subtitleFile,
                $this->taskRunFileFactory->createSubtitleFile($copyPath),
                $this->cleaningOptions(),
                $this->planAdmission->lineOverrides($realPath),
                $this->planAdmission->holds($realPath)->edits,
            )->log($this->resultHandler, __METHOD__);
            if ($cleaned->getStatus() === ResultStatus::Failure) {
                return Result::commandFailure('Could not clean the subtitle')->withCause($cleaned);
            }
            if ($cleaned->isNoOp() || !$cleaned->getValue() instanceof SubtitleFile) {
                return $this->nothingToClean($subtitleFile, $cleaned->getMessage());
            }
            $copy = $cleaned->getValue();
            $report = SubtitleCleaningReport::of($copy, false);
            $unsure = ThresholdRemovalWords::clause(
                array_map(ThresholdRemovalWords::entry(...), $copy->getCleanerData()->getThresholdRemovals()),
                $this->cleaningOptions()->purgeThreshold,
            );
            $reviewReason = $this->holdWhenUnsure($taskRunFile, $unsure, 'the cleaned subtitle waits');
            if ($this->holdsOutput() || $reviewReason !== null) {
                $keepCopy = true;
                $staged = ProcessOutcome::staged(new StagedFile($copyPath, $realPath, StagedFileRole::InPlace))->withReport($report);

                return Result::successWithObject($reviewReason === null ? $staged : $staged->needingALook($reviewReason));
            }

            $installed = $this->fileInstaller->installInPlaceEdit($taskRunFile, $copyPath)->log($this->resultHandler, __METHOD__);
            if ($installed->isFailure()) {
                return Result::fileSystemFailure('Could not install the cleaned subtitle')->withCause($installed);
            }

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markChanged()
                    // The run's media manager and media server checkboxes decide whether this is sent.
                    ->markNeedsUpdate()
                    ->report($report)
                    ->build(),
            );
        } finally {
            if (!$keepCopy) {
                if (is_file(WindowsLongPath::forPhp($copyPath))) {
                    @unlink(WindowsLongPath::forPhp($copyPath));
                }
                $this->outputTempPathProvider->release($copyPath);
            }
        }
    }

    /**
     * The unchanged outcome of a subtitle outside the languages to clean, or one already clean.
     *
     * @return Result<ProcessOutcome>
     */
    private function nothingToClean(SubtitleFile $subtitleFile, string $message): Result
    {
        if (!$this->subtitleLanguage->matchesLanguages($subtitleFile->getBaseName(), $this->cleaningOptions()->languages)) {
            $name = $this->subtitleLanguage->languageName($subtitleFile->getBaseName()) ?? 'Undetermined';
            return ItemResult::unchanged(TaskSkip::of(self::OUTSIDE_LANGUAGES, language: $name), $message);
        }

        return ItemResult::unchanged(TaskSkip::of(self::ALREADY_CLEAN), $message);
    }

    /**
     * A run a person starts on Automatic reads its files from the library database, as the other
     * subtitle tasks do, rather than walk the disk before it starts. A folder outside every
     * library is still walked, and a run that Bazarr or another trigger starts walks as before.
     */
    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::DATABASE;
    }
}

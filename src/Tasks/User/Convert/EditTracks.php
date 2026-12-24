<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
use App\MediaProcessing\Pipeline\Services\Mp4TrackDefaults;
use App\Tasks\Batch\Contracts\PlansAtRunStartInterface;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\DetailedMediaInfoCheck;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\Plans\TrackEditPresetSkip;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\TrackEdit\TrackEditConverter;
use App\Tasks\TrackEdit\TrackEditDefaultProjection;
use App\Tasks\TrackEdit\TrackEditDisposition;
use App\Tasks\TrackEdit\TrackEditMediaInfoNeed;
use App\Tasks\TrackEdit\TrackEditRepeatGuard;
use App\Tasks\TrackEdit\TrackEditStartPlanner;

/**
 * Reorders, drops, retags and re-flags tracks in MKV files and in the MP4 family.
 *
 * There are two plan sources and one executor. The Edit Tracks modal authors a
 * {@see TrackEditPlan} by hand, and a launch from the picker or from a schedule with a
 * recipe preset has the recipe compiler compute an entry from the file's immutable
 * snapshot. Either way {@see TrackEditApplier} routes it to mkvpropedit for a props-only
 * edit, an mkvmerge remux for a reorder or a drop, or an ffmpeg remux for an MP4, an M4V, or a MOV. A video whose
 * container cannot hold its edit is skipped, or converted to MKV with the edit by
 * {@see TrackEditConverter} while Convert Unsupported Videos to MKV is on. Every
 * applied change installs a new `media_files` version, bumping `[CMvN]`, through
 * FileInstaller.
 *
 * It is visible in the picker, declaring `requiresPlan: false`, and runs on a schedule and a
 * trigger with any preset. A schedule or a trigger whose presets would change a file again at every
 * run, such as a rule that removes tracks by a value the preset gives to a track by its position,
 * changes it once, and the next run skips it, as {@see \App\Tasks\TrackEdit\TrackEditRepeatGuard}
 * decides.
 *
 * @return Result<ProcessOutcome>
 */
#[Task(
    key                : 'c89a360c',
    label              : 'Edit Tracks',
    writesFiles        : true,
    schedulable        : Schedulable::Yes,
    triggerable        : Triggerable::Yes,
    keepsNoCopy        : true,
    fileHistoryRestores: true,
    stagesOutput       : true,
    // Edit Tracks opens on the original with the run's presets and its plan for the file, because
    // the dialog shows every change the task makes, and its Apply replaces the staged output.
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Tracks', 'editor' => 'track-editor',
    ]),
    description        : 'Audio, subtitle, and video tracks in MKV, MP4, M4V, and MOV files are reordered, removed, retagged, and given new flags. With ' . NameMark::OPEN . 'Convert Unsupported Videos to MKV' . NameMark::CLOSE . ' on, other videos are converted to MKV as they are edited.',
    icon               : 'fa-sliders',
    category           : 'edit',
    changeVerb         : 'edited',
    defaults           : [
        'include_extensions'            => VideoContainers::EDIT_TRACKS,
        'skip_processed'          => false,
        TrackEditConversion::OPTION => TrackEditConversion::DEFAULT,
    ],
    // `ask_connections_to_rescan` is a master option, declared in
    // {@see \App\Tasks\Execution\Models\MasterOptions} under the `side_effects` section,
    // because they mean the same thing for every batch task and a key cannot be owned by
    // both tables at once. The Edit Tracks dialog still posts them, and a posted master key
    // reaches RunOptions through TaskOptionApplier as a posted task key reaches
    // TaskRunOptions.
    optionsSchema      : [
        [
            'key'         => TrackEditConversion::OPTION,
            'type'        => 'checkbox',
            'label'       => TrackEditConversion::LABEL,
            'description' => 'A video whose container cannot hold its edit, such as an AVI, a WebM, or a MOV whose edit needs a language or a flag a MOV cannot hold, is converted to MKV and edited in the same run. '
                . 'Nothing is encoded again, and a video that the presets leave as it is stays as it is. '
                . 'When this is off, the run skips such a video.',
            'folded'      => true,
        ],
    ],
    // Required Extensions was mkv, mp4, and m4v before version 3, when Edit Tracks took MOV. A
    // preset or schedule saved before then holds that list because the Run Task panel saves every
    // value it shows, so it takes MOV too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 3, 'value' => ['mkv', 'mp4', 'm4v'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    mutatesFiles       : true,
    sharedOptionDescriptions: [FinishedOutput::OPTION => FinishedOutput::DESCRIPTION_WITH_MKV_EDITS],
    leavesDiscTreesWhole: true,
    planClass          : TrackEditPlan::class,
    requiresPlan       : false,
    toolsFor: [
        'An MKV edited where it stands' => [ExternalTool::MkvPropEdit],
        'An MKV it rewrites' => [ExternalTool::MkvMerge],
        'An MP4, M4V, or MOV' => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        'A video it converts to MKV' => [ExternalTool::MkvMerge, ExternalTool::Ffprobe, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    removesTracks: true,
    takesFilesOut: true,
    removesFilesTitle: 'Puts an MKV file in place of a video that it has to convert, and the original goes to the trash. This happens only while ' . NameMark::OPEN . 'Convert Unsupported Videos to MKV' . NameMark::CLOSE . ' is on.',
    searchTerms: ['default track', 'forced', 'language', 'mkvpropedit'],
)]
class EditTracks extends AbstractBatchProcessor implements UsesDetailedMediaInfoInterface, PlansAtRunStartInterface
{
    /** Whether the run has said how many videos it converts. A run has one instance of the task. */
    private bool $saidConversions = false;

    /**
     * A recipe reads the fields {@see TrackEditMediaInfoNeed} names, so a file whose fast read can
     * hide one of them is edited only once its Detailed MediaInfo is read.
     */
    #[\Override]
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        return TrackEditMediaInfoNeed::fields();
    }

    #[\Override]
    public static function detailedMediaInfoLabelTitle(): string
    {
        return NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it edits the file, because a recipe can pick a track by its codec, channels, bit rate, or HDR format, and a fast read can get those wrong.");
    }

    #[SkipReason(when: 'No library scan has read the file, so the library holds no MediaInfo to check the edit against.', blocked: true)]
    private const string NO_MEDIAINFO = 'No MediaInfo. Run a scan first';

    #[SkipReason(when: 'The library has a row for the file but no MediaInfo record under it.', blocked: true)]
    private const string MEDIAINFO_UNAVAILABLE = 'MediaInfo is unavailable for this file';

    #[SkipReason(when: 'The run carries an edit plan from *Edit Tracks*, and the plan does not name the file.')]
    private const string NOT_PLANNED = 'The track edit plan has no entry for this file';

    #[SkipReason(when: 'The video is neither MKV nor of the MP4 family, as an AVI or a WebM is, and *Convert Unsupported Videos to MKV* is off.', blocked: true)]
    private const string VIDEO_NOT_CONVERTED = '*Edit Tracks* cannot write the tracks of a video in the {container} format. Turn on *Convert Unsupported Videos to MKV* to edit it';

    #[SkipReason(when: 'The video is in a format that cannot be converted to MKV, as a WMV is.', blocked: true)]
    private const string VIDEO_NOT_CONVERTIBLE = '*Edit Tracks* cannot edit the tracks of a video in the {container} format, because it cannot be converted to MKV';

    #[SkipReason(when: 'The file is no video, as an MP3 is, even when a run lists its extension.', blocked: true)]
    private const string OTHER_CONTAINER = 'Track edits skip the "{container}" container. *Convert to MKV* first';

    #[SkipReason(when: 'The file is an MP4, the edit would leave a kind of track with no *Default* track, which an MP4 cannot hold, and *Convert Unsupported Videos to MKV* is off.', blocked: true)]
    private const string MP4_NEEDS_DEFAULT = 'An MP4 cannot hold this edit, because it needs a *Default* {kind} track. Turn on *Convert Unsupported Videos to MKV* to edit it';

    #[SkipReason(when: 'The file is an MP4, an M4V, or a MOV and the edit needs the *Original* flag, which none of them holds, or the file is a MOV and the edit needs a language that QuickTime\'s own table of languages does not hold, or a *Forced*, *Hearing Impaired (SDH)*, *Visually Impaired (AD)*, or *Commentary* flag, none of which a MOV holds, or a track the edit leaves holds such a language already, and *Convert Unsupported Videos to MKV* is off.', blocked: true)]
    private const string MOV_CANNOT_HOLD = '{file} cannot hold this edit, because it cannot hold {what}. Turn on *Convert Unsupported Videos to MKV* to edit it';

    #[SkipReason(when: 'A preset of the run has Skip the File as the If None Match setting of its Tracks to Keep, and no audio track, or no subtitle track, of the file other than a commentary track matches the languages it keeps.')]
    private const string PRESET_KEEPS_NO_TRACK = 'No {track} other than a commentary track matches *Tracks to Keep*, and the preset skips such a file, because its *If None Match* setting is *Skip the File*';

    #[SkipReason(when: 'A schedule or a trigger started the run with one preset, the tracks of the file are as an earlier run of the preset left them, and every further run would change them again, because the edits of the preset undo or repeat one another.', blocked: true)]
    private const string PRESET_NEVER_SETTLES = 'The tracks are as one run of the preset {preset} leaves them, and every further run would change them again, because the edits of the preset undo or repeat one another. Change the preset so that a second run leaves the file as it is';

    #[SkipReason(when: 'A schedule or a trigger started the run with several presets, the tracks of the file are as an earlier run of the presets left them, and every further run would change them again, because the edits of the presets undo or repeat one another.', blocked: true)]
    private const string PRESETS_NEVER_SETTLE = 'The tracks are as one run of the presets {presets} leaves them, and every further run would change them again, because the edits of the presets undo or repeat one another. Change the presets so that a second run leaves the file as it is';

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        private readonly TaskPlanRegistry $taskPlanRegistry,
        private readonly TrackEditApplier $trackEditApplier,
        private readonly MediaInfoService $mediainfoService,
        private readonly TrackEditRepeatGuard $repeatGuard,
        private readonly TrackEditStartPlanner $startPlanner,
        private readonly TrackEditConverter $converter,
        private readonly TrackEditConversion $conversion,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly StagingSkips $stagingSkips,
        private readonly TaskRunHistory $taskRunHistory,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * While the run converts, it also takes the videos Edit Tracks cannot write, unless a person
     * set its extensions, as {@see TrackEditConversion::extensions()} decides.
     *
     * @return Result<null>
     */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        if ($this->converts()) {
            $listed = array_values(array_map(Cast::toString(...), $this->runOptions->getIncludeExtensions()));
            $this->runOptions->replaceIncludeExtensions($this->conversion->extensions($listed));
        }

        return parent::prepareDiscovery();
    }

    /**
     * Says once, before the first file, how many videos the run converts, which the launch counted
     * in its plan. A video whose last output waits in Staged Files, or was rejected, is skipped
     * rather than converted, so it is not counted.
     */
    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if ($this->saidConversions || !$this->converts() || !$plan instanceof TrackEditPlan) {
            return;
        }
        $this->saidConversions = true;
        $skips = $this->stagingSkips->forTask($this->taskRunHistory->currentTaskKey());
        $videos = count(array_filter($plan->entries(), static fn(TrackEditEntry $entry): bool => $entry->converts && $skips->reportFor($entry->mediaFileId) === null));
        if ($videos > 0) {
            $this->logger->info(CountFormatter::withNoun($videos, 'video', 'videos') . match (true) {
                $this->runOptions->isDryRun() => ' would be converted to MKV with ' . ($videos === 1 ? 'its' : 'their') . ' edits.',
                $videos === 1 => ' is converted to MKV with its edits.',
                default => ' are converted to MKV with their edits.',
            }, LogCategory::forClass(self::class));
        }
    }

    private function converts(): bool
    {
        return Cast::toBool($this->taskRunOptions->get(TrackEditConversion::OPTION, TrackEditConversion::DEFAULT), TrackEditConversion::DEFAULT);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();

        // Track metadata comes from the mediainfo_* tables rather than a live probe.
        $mediainfoResult = $this->mediainfoService->getMediaInfo($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            if (WorkStops::in($mediainfoResult) !== null) {
                return Result::invalidMetadataFailure('Could not read the MediaInfo of the file')->withCause($mediainfoResult);
            }
            // A file with no stored MediaInfo has not been scanned yet, which is a skip.
            return ItemResult::skippedReason(TaskSkip::of(self::NO_MEDIAINFO))->withCategory(LogCategory::forClass(self::class));
        }
        $record = $mediainfoResult->getValue();
        if (!$record instanceof MediaInfoRecord) {
            return ItemResult::skippedReason(TaskSkip::of(self::MEDIAINFO_UNAVAILABLE))->withCategory(LogCategory::forClass(self::class));
        }

        // The worker consumes the immutable launch-time plan alone. The launch and preview
        // compiler boundary interprets the presets and the recipes.
        $entry = $this->taskPlanRegistry->entryForPath($realPath);
        if (!$entry instanceof TrackEditEntry) {
            return ItemResult::skippedReason(TaskSkip::of(self::NOT_PLANNED))->withCategory(LogCategory::forClass(self::class));
        }
        // A plan the launch made from a fast read can name the wrong track. The run's check left
        // the file out while its row is still that read, so a file that reaches this point has
        // been read in detail since, and it waits for a plan made from that read.
        if ($entry->fastRead) {
            $this->logger->info(DetailedMediaInfoCheck::PLANNED_FROM_FAST_READ . ' File: ' . LogText::path($realPath), LogCategory::forClass(self::class));

            return Result::successWithObject(
                ProcessOutcome::deferred(FileUseCause::DetailedMediaInfo, reason: DetailedMediaInfoCheck::PLANNED_FROM_FAST_READ)
                    ->withReport(FileReport::summary(DetailedMediaInfoCheck::PLANNED_FROM_FAST_READ)),
                DetailedMediaInfoCheck::PLANNED_FROM_FAST_READ,
                LogLevel::Info,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($entry->unsettledPresets !== [] || $entry->presetSkip !== null) {
            // The launch read the tracks the file had then, so a file another app replaced since
            // fails as any file that no longer matches its plan does, because the reason to skip it
            // was found in the tracks it had.
            $source = $this->trackEditApplier->validateSourceInventory($taskRunFile, $entry, $record)->log($this->resultHandler, __METHOD__);
            if ($source->isFailure()) {
                return Result::commandFailure('Could not apply the track edits')->withCause($source);
            }
            $skip = $entry->presetSkip === null ? self::neverSettles($entry->unsettledPresets) : self::presetSkip($entry->presetSkip, $taskRunFile->getExtension());

            return ItemResult::skippedReason($skip)->withCategory(LogCategory::forClass(self::class));
        }

        // A launch a moment after another of the same presets was planned before the other run
        // left the file, so the file is checked again here, and one the other run left is skipped
        // as the launch would have skipped it, rather than fail because its tracks are no longer
        // the ones the plan was made from.
        if ($entry->repeatCheck !== null && $this->repeatGuard->leftSincePlan($entry->repeatCheck, $record, $entry, time())) {
            return ItemResult::skippedReason(self::neverSettles($entry->repeatCheck->presets))->withCategory(LogCategory::forClass(self::class));
        }

        $dryRun = $this->runOptions->isDryRun();
        $converts = $this->converts() && $this->converter->isNeeded($taskRunFile, $entry, $record);
        // A file only an MKV could be edited in, and whose tracks need no edit, keeps its container.
        if ($this->converts() && !$converts && $this->editNeedsMkv($taskRunFile, $entry, $record)) {
            return Result::successWithObject(self::alreadyMatches());
        }

        // The applier both decides and performs the edit, either an in-place mkvpropedit or
        // a remux and install, so the claim comes before it is invoked. A dry run never
        // claims, because the helper is a no-op there.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        if ($converts) {
            return $dryRun
                ? Result::successWithObject(
                    (new ProcessOutcomeBuilder())->markWouldChange()->report($this->convertedReport($taskRunFile, $entry, $record, true))->build(),
                    'Dry run: would convert the video to MKV and edit its tracks.',
                    LogLevel::Verbose,
                )->withCategory(LogCategory::forClass(self::class))
                : $this->convertWithEdits($taskRunFile, $entry, $record);
        }

        $applyResult = $this->trackEditApplier->apply($taskRunFile, $entry, $record, $dryRun, offersConversion: true)->log($this->resultHandler, __METHOD__);
        if ($applyResult->isFileInUseNoOp()) {
            return HardLinkGuard::deferral($applyResult);
        }
        // A MOV whose copy would lose a language QuickTime's table does not hold, on a track the
        // edit leaves, is made an MKV while the run may convert, and is skipped with why otherwise.
        $lostLanguage = $applyResult->isFailure() ? MovLanguageRefusal::in($applyResult) : null;
        if ($lostLanguage !== null) {
            $this->trackEditApplier->cleanup();
            if ($this->converts()) {
                return $dryRun
                    ? Result::successWithObject(
                        (new ProcessOutcomeBuilder())->markWouldChange()->report($this->convertedReport($taskRunFile, $entry, $record, true))->build(),
                        'Dry run: would convert the video to MKV and edit its tracks.',
                        LogLevel::Verbose,
                    )->withCategory(LogCategory::forClass(self::class))
                    : $this->convertWithEdits($taskRunFile, $entry, $record);
            }

            return ItemResult::skippedReason(TaskSkip::of(
                self::MOV_CANNOT_HOLD,
                file: MovTrackLimits::fileOf($taskRunFile->getExtension()),
                what: MovLanguageRefusal::languageIn($lostLanguage->getMessage()) ?? 'a language of the file',
            ))->withCategory(LogCategory::forClass(self::class));
        }
        if ($applyResult->isFailure()) {
            return Result::commandFailure('Could not apply the track edits')->withCause($applyResult);
        }

        $disposition = $applyResult->getValue();
        return match ($disposition) {
            TrackEditDisposition::Changed => $dryRun
                ? Result::successWithObject(
                    (new ProcessOutcomeBuilder())->markWouldChange()->report($this->editedReport($entry, $record, true))->build(),
                    'Dry run: would edit tracks.',
                    LogLevel::Verbose,
                )->withCategory(LogCategory::forClass(self::class))
                : Result::successWithObject($this->changedOutcome($this->editedReport($entry, $record, false))),
            TrackEditDisposition::Completed => Result::successWithObject(self::alreadyMatches()),
            TrackEditDisposition::Skipped => ItemResult::skippedReason($this->appliedSkip($taskRunFile, $entry, $record))->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /**
     * Plans the files of a delayed launch, such as a Bazarr trigger's, when its run starts, as
     * {@see TrackEditStartPlanner} does, and answers a no-op for a run whose launch planned them.
     */
    #[\Override]
    public function planAtRunStart(array $options, array $targetPaths, bool $runsAgain): Result
    {
        return $this->startPlanner->plan($options, $targetPaths, $runsAgain, DetailedMediaInfoCheck::readsTheFileItself($this->runOptions));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->trackEditApplier->cleanup();
        $this->converter->cleanup();
    }

    /**
     * Converts the video and edits it in one new file. One whose conversion had to leave a track
     * out waits in Staged Files with the reason, as Convert to MKV's does.
     *
     * @return Result<ProcessOutcome>
     */
    private function convertWithEdits(TaskRunFile $taskRunFile, TrackEditEntry $entry, MediaInfoRecord $record): Result
    {
        $report = $this->convertedReport($taskRunFile, $entry, $record, false);
        $result = $this->converter->convert($taskRunFile, $entry, $record)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Result::commandFailure('Could not convert the video to MKV with its track edits')->withCause($result);
        }
        $converted = $result->getValue();
        $report = $converted->note === '' ? $report : $report->withDetail(FileReportDetail::text($converted->note));
        if ($converted->leftOut === '') {
            return Result::successWithObject($this->changedOutcome($report));
        }

        return Result::successWithObject(
            $this->changedOutcome($report->withDetail(FileReportDetail::text($converted->leftOut)))->needingALook($converted->leftOut),
        );
    }

    /** What the conversion did, above what {@see editedReport()} says of the edit. */
    private function convertedReport(TaskRunFile $taskRunFile, TrackEditEntry $entry, MediaInfoRecord $record, bool $dryRun): FileReport
    {
        $edited = $this->editedReport($entry, $record, $dryRun);
        $report = FileReport::summary(sprintf(
            '%s %s to MKV and %s',
            $dryRun ? 'Would convert' : 'Converted',
            strtoupper($taskRunFile->getExtension()),
            lcfirst($dryRun ? (string) preg_replace('/^Would /', '', $edited->summary) : $edited->summary),
        ));

        return array_reduce($edited->details, static fn(FileReport $said, FileReportDetail $detail): FileReport => $said->withDetail($detail), $report);
    }

    /**
     * The reason a file whose presets would change it at every run is skipped, which names them in
     * quotation marks, as "A", "A" and "B", or "A", "B", and "C".
     *
     * @param list<string> $presets
     */
    private static function neverSettles(array $presets): TaskSkip
    {
        $quoted = array_map(static fn(string $name): string => '"' . $name . '"', $presets);
        if (count($quoted) === 1) {
            return TaskSkip::of(self::PRESET_NEVER_SETTLES, preset: $quoted[0]);
        }
        $last = array_pop($quoted);
        $names = count($quoted) === 1 ? $quoted[0] . ' and ' . $last : implode(', ', $quoted) . ', and ' . $last;

        return TaskSkip::of(self::PRESETS_NEVER_SETTLE, presets: $names);
    }

    private static function alreadyMatches(): ProcessOutcome
    {
        return (new ProcessOutcomeBuilder())->markEvaluated()->report(FileReport::summary('The tracks already match the edit'))->build();
    }

    /** Whether the file's own container cannot be written with the tracks the plan asks for. */
    private function editNeedsMkv(TaskRunFile $taskRunFile, TrackEditEntry $entry, MediaInfoRecord $record): bool
    {
        return TrackEditConversion::isUnsupportedVideo($taskRunFile->getRealPath())
            || Mp4TrackDefaults::refusedKind($taskRunFile->getExtension(), TrackEditDefaultProjection::streams($entry, $record)) !== null
            || MovTrackLimits::unheld($taskRunFile->getExtension(), TrackEditDefaultProjection::written($entry)) !== null;
    }

    /**
     * The reason the applier skipped the file. It skips a container it cannot edit, an MP4 the
     * edit would leave with no Default track of a kind, and a MOV the edit would leave with a
     * language or a flag it cannot hold, and asks the same questions of Mp4TrackDefaults and
     * MovTrackLimits that the applier asks.
     */
    private function appliedSkip(TaskRunFile $taskRunFile, TrackEditEntry $entry, MediaInfoRecord $record): TaskSkip
    {
        $container = strtolower($taskRunFile->getExtension());
        $kind = Mp4TrackDefaults::refusedKind($container, TrackEditDefaultProjection::streams($entry, $record));
        $unheld = MovTrackLimits::unheld($container, TrackEditDefaultProjection::written($entry));

        return match (true) {
            $kind !== null => TaskSkip::of(self::MP4_NEEDS_DEFAULT, kind: $kind),
            $unheld !== null => TaskSkip::of(self::MOV_CANNOT_HOLD, file: MovTrackLimits::fileOf($container), what: $unheld),
            TrackEditConversion::isUnsupportedVideo($taskRunFile->getRealPath()) => TaskSkip::of(self::VIDEO_NOT_CONVERTED, container: strtoupper($container)),
            TrackEditConversion::isUnreadableVideo($taskRunFile->getRealPath()) => TaskSkip::of(self::VIDEO_NOT_CONVERTIBLE, container: strtoupper($container)),
            default => TaskSkip::of(self::OTHER_CONTAINER, container: $container),
        };
    }

    /**
     * The Changed outcome. The item is always marked changed, and only the downstream
     * rescan, meaning needsUpdate, is gated by the run's `ask_connections_to_rescan` option.
     *
     * It is read live here and never latched in the constructor. RunOptions is a DI
     * singleton and one worker drains many jobs, so a constructor read would freeze the
     * first job's answer for every job after it.
     *
     * Marking needsUpdate is what makes
     * {@see \App\Tasks\Batch\Processors\GroupCompletionTracker} fire at title-group
     * completion. It reads the same option again, so leaving it off skips the flag and the
     * send.
     */
    private function changedOutcome(FileReport $report): ProcessOutcome
    {
        $builder = (new ProcessOutcomeBuilder())->markChanged()->report($report);
        if ($this->runOptions->isAskConnectionsToRescan()) {
            $builder->markNeedsUpdate();
        }
        return $builder->build();
    }

    /**
     * What the edit did, for the task monitor: the tracks it removed as tags, named by kind
     * and language with the title on hover. An edit that removed nothing changed the kept
     * tracks' order or properties, which the summary says without listing them.
     */
    private function editedReport(TrackEditEntry $entry, MediaInfoRecord $record, bool $dryRun): FileReport
    {
        $dropped = $this->trackEditApplier->droppedTracks($entry, $record);
        if ($dropped === []) {
            return FileReport::summary($dryRun ? 'Would edit the tracks' : 'Edited the tracks');
        }

        $items = [];
        foreach ($dropped as $track) {
            $items[] = [
                'text'  => ucfirst($track['type']->value) . ($track['language'] !== '' ? ', ' . $track['language'] : ''),
                'title' => $track['title'],
            ];
        }
        $count = count($dropped);
        $verb = $dryRun ? 'Would remove' : 'Removed';

        return FileReport::summary(sprintf('%s %s', $verb, CountFormatter::withNoun($count, 'track', 'tracks')))
            ->withDetail(FileReportDetail::tags($verb, $items, FileReportTagTone::Removed));
    }

    /**
     * The reason a preset of the launch skipped the file, as the plan entry names it.
     */
    private static function presetSkip(TrackEditPresetSkip $skip, string $container): TaskSkip
    {
        $noun = match ($skip->kind) {
            StreamKind::Audio => 'audio',
            StreamKind::Text => 'subtitle',
            StreamKind::Video => 'video',
        };

        return match ($skip->code) {
            TrackCompilationNoteCode::Mp4WithoutDefault => TaskSkip::of(self::MP4_NEEDS_DEFAULT, kind: $noun),
            TrackCompilationNoteCode::MovCannotHold => TaskSkip::of(self::MOV_CANNOT_HOLD, file: MovTrackLimits::fileOf($container), what: $skip->unheld),
            default => TaskSkip::of(self::PRESET_KEEPS_NO_TRACK, track: $noun . ' track'),
        };
    }
}

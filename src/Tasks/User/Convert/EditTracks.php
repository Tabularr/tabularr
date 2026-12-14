<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\Mp4TrackDefaults;
use App\Tasks\Batch\Contracts\PlansAtRunStartInterface;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\DetailedMediaInfoCheck;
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
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\Plans\TrackEditPresetSkip;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackEditDefaultProjection;
use App\Tasks\TrackEdit\TrackEditDisposition;
use App\Tasks\TrackEdit\TrackEditMediaInfoNeed;
use App\Tasks\TrackEdit\TrackEditRepeatGuard;
use App\Tasks\TrackEdit\TrackEditStartPlanner;

/**
 * Reorders, drops, retags and re-flags tracks in mkv and mp4 files.
 *
 * There are two plan sources and one executor. The Edit Tracks modal authors a
 * {@see TrackEditPlan} by hand, and a launch from the picker or from a schedule with a
 * recipe preset has the recipe compiler compute an entry from the file's immutable
 * snapshot. Either way {@see TrackEditApplier} routes it to mkvpropedit for a props-only
 * edit, an mkvmerge remux for a reorder or a drop, or an ffmpeg remux for mp4. Every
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
    description        : 'Audio, subtitle, and video tracks in MKV, MP4, and M4V files are reordered, removed, retagged, and given new flags.',
    icon               : 'fa-sliders',
    category           : 'edit',
    changeVerb         : 'edited',
    defaults           : [
        'include_extensions'            => VideoContainers::EDIT_TRACKS,
        'skip_processed'          => false,
    ],
    // `ask_connections_to_rescan` is a master option, declared in
    // {@see \App\Tasks\Execution\Models\MasterOptions} under the `side_effects` section,
    // because they mean the same thing for every batch task and a key cannot be owned by
    // both tables at once. The Edit Tracks dialog still posts them, and a posted master key
    // reaches RunOptions through TaskOptionApplier as a posted task key reaches
    // TaskRunOptions.
    optionsSchema      : [],
    mutatesFiles       : true,
    leavesDiscTreesWhole: true,
    planClass          : TrackEditPlan::class,
    requiresPlan       : false,
    toolsFor: [
        'An MKV edited where it stands' => [ExternalTool::MkvPropEdit],
        'An MKV it rewrites' => [ExternalTool::MkvMerge],
        'An MP4 or M4V' => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
)]
class EditTracks extends AbstractBatchProcessor implements UsesDetailedMediaInfoInterface, PlansAtRunStartInterface
{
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
        return "Waits for a file's Detailed MediaInfo before it edits the file, because a recipe can pick a track by its codec, channels, bit rate, or HDR format, and a fast read can get those wrong.";
    }

    #[SkipReason(when: 'No library scan has read the file, so the library holds no MediaInfo to check the edit against.', blocked: true)]
    private const string NO_MEDIAINFO = 'No MediaInfo. Run a scan first';

    #[SkipReason(when: 'The library has a row for the file but no MediaInfo record under it.', blocked: true)]
    private const string MEDIAINFO_UNAVAILABLE = 'MediaInfo is unavailable for this file';

    #[SkipReason(when: 'The run carries an edit plan from Edit Tracks, and the plan does not name the file.')]
    private const string NOT_PLANNED = 'The track edit plan has no entry for this file';

    #[SkipReason(when: 'The file is neither MKV nor MP4, as an AVI or a WebM is, even when a run lists its extension.', blocked: true)]
    private const string OTHER_CONTAINER = 'Track edits skip the "{container}" container. Convert to MKV first';

    #[SkipReason(when: 'The file is an MP4 and the edit would leave a kind of track with no Default track, which an MP4 cannot hold.', blocked: true)]
    private const string MP4_NEEDS_DEFAULT = 'Track edits skip this file because MP4 requires a Default {kind} track. Convert to MKV first';

    #[SkipReason(when: 'A preset of the run has Skip the File as the If None Match setting of its Tracks to Keep, and no audio track, or no subtitle track, of the file other than a commentary track matches the languages it keeps.')]
    private const string PRESET_KEEPS_NO_TRACK = 'No {track} other than a commentary track matches Tracks to Keep, and the preset skips such a file, because its If None Match setting is Skip the File';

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
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();

        // Track metadata comes from the mediainfo_* tables rather than a live probe.
        $mediainfoResult = $this->mediainfoService->getMediaInfo($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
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
            $skip = $entry->presetSkip === null ? self::neverSettles($entry->unsettledPresets) : self::presetSkip($entry->presetSkip);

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

        // The applier both decides and performs the edit, either an in-place mkvpropedit or
        // a remux and install, so the claim comes before it is invoked. A dry run never
        // claims, because the helper is a no-op there.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $applyResult = $this->trackEditApplier->apply($taskRunFile, $entry, $record, $dryRun)->log($this->resultHandler, __METHOD__);
        if ($applyResult->isFileInUseNoOp()) {
            return HardLinkGuard::deferral($applyResult);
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
            TrackEditDisposition::Completed => Result::successWithObject((new ProcessOutcomeBuilder())->markEvaluated()->report(FileReport::summary('The tracks already match the edit'))->build()),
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

    /**
     * The reason the applier skipped the file. It skips a container it cannot edit, and an
     * MP4 the edit would leave with no Default track of a kind, and asks the same question
     * of Mp4TrackDefaults that the applier asks.
     */
    private function appliedSkip(TaskRunFile $taskRunFile, TrackEditEntry $entry, MediaInfoRecord $record): TaskSkip
    {
        $container = strtolower($taskRunFile->getExtension());
        $kind = Mp4TrackDefaults::refusedKind($container, TrackEditDefaultProjection::streams($entry, $record));

        return $kind === null
            ? TaskSkip::of(self::OTHER_CONTAINER, container: $container)
            : TaskSkip::of(self::MP4_NEEDS_DEFAULT, kind: $kind);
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
    private static function presetSkip(TrackEditPresetSkip $skip): TaskSkip
    {
        $noun = match ($skip->kind) {
            StreamKind::Audio => 'audio',
            StreamKind::Text => 'subtitle',
            StreamKind::Video => 'video',
        };

        return $skip->code === TrackCompilationNoteCode::Mp4WithoutDefault
            ? TaskSkip::of(self::MP4_NEEDS_DEFAULT, kind: $noun)
            : TaskSkip::of(self::PRESET_KEEPS_NO_TRACK, track: $noun . ' track');
    }
}

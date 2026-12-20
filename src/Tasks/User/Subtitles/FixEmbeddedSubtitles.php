<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixFailureReason;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedSubtitleFixer;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipNote;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SkipsMovedPlanTracks;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackTaskOption;

/**
 * Fix Subtitle Files for the SRT tracks inside a video: each track is extracted, fixed with the
 * same options, and put back in its own position with its own properties in one rewrite.
 *
 * The options are Fix Subtitle Files' schema and defaults, so a preset or a preview means the
 * same for a sidecar and an embedded track. Each track is fixed by {@see FixPreview}, the
 * engine the Fix panel previews with, so the track written is the After text the user saw.
 * An extracted track's name carries its language, which decides the clean's language
 * gate as a sidecar's name does.
 *
 * An MP4 text track shows one cue at a time, and a cue that overlaps another is written with
 * no duration. Fix Subtitle Files makes such overlaps, as when it moves a sound description to the
 * top beside its dialogue. For an MP4 this task therefore removes every overlap as the last
 * step of the fix, or with Remove MP4 Cue Overlaps off fails the video rather than lose
 * the cues. A Matroska track keeps its overlaps.
 *
 * Every option is read live, because the task is a container singleton and one worker
 * drains many jobs.
 */
#[Task(
    key          : '2b024fe0',
    label        : 'Fix Embedded Subtitles',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'fix',
    ]),
    description  : 'The timing, line breaks, SDH placement, and pacing of the SRT tracks inside a video are fixed.',
    icon         : 'fa-wand-magic',
    category     : 'subtitles',
    defaults     : [
        ...TrackTaskOption::DEFAULTS,
        'include_extensions'   => ContainerFormat::EXTENSIONS,
        'skip_processed' => false,
        'check_file_use' => true,
        ...FixSubtitleFiles::FIX_DEFAULTS,
        self::MP4_OVERLAP_REMOVAL => self::DEFAULT_MP4_OVERLAP_REMOVAL,
    ],
    // Edit Subtitles replaces the run-wide Tracks selection with each video's planned tracks.
    planClass    : VideoSubtitlePlan::class,
    optionsSchema: [
        // Required Track Roles stays open, and the two that narrow it further fold with the fix's own.
        TrackTaskOption::FIELDS[0],
        [...TrackTaskOption::FIELDS[1], 'folded' => true],
        [...TrackTaskOption::POSITION_FIELD, 'folded' => true],
        ...FixSubtitleFiles::OPTIONS_SCHEMA,
        ['key'         => self::MP4_OVERLAP_REMOVAL, 'type' => 'checkbox', 'label' => 'Remove MP4 Cue Overlaps',
            'description' => 'Cues that overlap in an MP4 are shortened or merged, because an MP4 text track shows one cue at a time. When this is off, a video whose fixed track would have overlapping cues fails and is left as it is.',
            'heading'     => 'MP4 Files', 'folded' => true],
    ],
    builtInPresets: FixBuiltInPresets::EMBEDDED,
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
    ],
)]
class FixEmbeddedSubtitles extends AbstractBatchProcessor
{
    use SkipsFilesOffThePlan;
    use SkipsMovedPlanTracks;
    use SkipsStaleMediaInfo;

    public const string MP4_OVERLAP_REMOVAL = 'mp4_overlap_removal';

    public const bool DEFAULT_MP4_OVERLAP_REMOVAL = true;

    private const string CATEGORY = self::class;

    #[SkipReason(when: 'The video holds no subtitle track, as mkvmerge reads a Matroska file or ffprobe reads any other container.')]
    private const string NO_SUBTITLE_TRACK = 'No subtitle track';

    #[SkipReason(when: 'No SRT track of the video passes the *Tracks* options, or a run from *Edit Subtitles* planned none. The details list why each track was left out.')]
    private const string NO_TRACK_MATCHES = 'No subtitle track matches the *Tracks* options';

    #[SkipReason(when: 'None of the selected tracks could be extracted as a subtitle the fix reads.')]
    private const string NO_SRT_TRACK = 'No SRT subtitle track to fix';

    #[SkipReason(when: 'The one selected track would come out of the fix with every cue as it was.')]
    private const string TRACK_NEEDS_NO_FIX = '1 subtitle needs no fix';

    #[SkipReason(when: 'Every selected track would come out of the fix with every cue as it was. The details name each track.')]
    private const string TRACKS_NEED_NO_FIX = '{count} subtitles need no fix';

    #[SkipReason(when: 'No track changes, and the one selected track extracts as an empty file.')]
    private const string TRACK_EMPTY = '1 subtitle is empty';

    #[SkipReason(when: 'No track changes, and this many selected tracks extract as empty files.')]
    private const string TRACKS_EMPTY = '{count} subtitles are empty';

    #[SkipReason(when: 'No track changes, and the fix would take every cue out of the one selected track, or more than half the cues of a track of more than 10. The track stays as it is. Its tag says in its tooltip how many cues the fix would keep.', blocked: true)]
    private const string TRACK_LOSES_TOO_MUCH = '1 subtitle would lose too many cues';

    #[SkipReason(when: 'No track changes, and the fix would take every cue out of this many selected tracks, or more than half the cues of a track of more than 10. The tracks stay as they are. Each tag says in its tooltip how many cues the fix would keep.', blocked: true)]
    private const string TRACKS_LOSE_TOO_MUCH = '{count} subtitles would lose too many cues';

    #[SkipReason(when: 'No track changes, and the tracks were left for different reasons, such as one that needs no fix and one that is empty. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.')]
    private const string LEFT_FOR_REASONS = '{count} subtitles were left as they were, for {reasons} different reasons';

    #[SkipReason(when: 'No track changes, the tracks were left for different reasons, and the fix would take too many cues out of one of them, which a person looks at. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.', blocked: true)]
    private const string LEFT_NEEDING_A_LOOK = '{count} subtitles were left as they were, for {reasons} different reasons, and some need a look';

    public function __construct(
        Config                                             $config,
        LoggerInterface                                    $logger,
        ResultHandler                                      $resultHandler,
        private readonly SubtitlesWorkflow                 $subtitlesWorkflow,
        private readonly SubtitleTrackProvider             $subtitleTrackProvider,
        private readonly MkvMergeProvider                  $mkvMergeProvider,
        private readonly SubtitleHelper                    $subtitleHelper,
        private readonly ContainerSubtitleTracks $containerTracks,
        private readonly LiveFileQuery                     $liveFileQuery,
        private readonly TaskRunOptions                    $taskRunOptions,
        private readonly EmbeddedSubtitleFixer              $trackFixer,
        private readonly VideoSubtitlePlanAdmission        $planAdmission,
        private readonly SubtitleTrackSelectionFactory $trackSelection,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /** Every live video holding an SRT text track, as the extension resolver names one. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $where = SqlFragment::raw(<<<SQL
            (
                mt.codec_id IN ('S_TEXT/UTF8', 'S_TEXT/ASCII')
                OR UPPER(mt.codec_id) = 'TX3G'
                OR UPPER(mt.format) IN ('UTF-8', 'SUBRIP', 'TIMED TEXT')
              )
            SQL);

        return $this->liveFileQuery->select($this->liveFileQuery->hasTrack('mediainfo_text_tracks', 'mt', $where), $allocator);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($realPath), LogCategory::forClass(self::CATEGORY));

        $refusal = $this->planAdmission->refusal($realPath);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $realPath, LogCategory::forClass(self::CATEGORY));
        }

        $tracksResult = $this->tracks($taskRunFile);
        $staleSkip = $this->staleMediaInfoSkip($tracksResult, $realPath, LogCategory::forClass(self::CATEGORY));
        if ($staleSkip !== null) {
            return $staleSkip;
        }
        if ($tracksResult->isFailure()) {
            return Result::dependencyFailure('Could not read the subtitle tracks')->withCause($tracksResult);
        }
        $tracks = $tracksResult->getValue();
        if ($tracks->isEmpty()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_SUBTITLE_TRACK))->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($this->planAdmission->tracksMoved($realPath, $tracks)) {
            return $this->trackMovedSkip($realPath, LogCategory::forClass(self::CATEGORY));
        }
        $planned = $this->planAdmission->plannedTracks($realPath);
        $selection = $this->trackSelection->select($tracks, $planned, [], ['srt']);
        $tracks = $selection->tracks;
        if ($tracks->isEmpty()) {
            return ItemResult::unchanged($selection->skip(TaskSkip::of(self::NO_TRACK_MATCHES)));
        }

        $taskRunFile->setItemDataValue('tracks', $tracks);

        // The workflow extracts, fixes and re-muxes the video from here on, so it is
        // claimed for the whole duration. A dry run never claims.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // Read once per item and never latched, as the class docblock says.
        $taskOptions = $this->taskRunOptions->all();
        $oneCueAtATime = ContainerFormat::fromExtension($taskRunFile->getExtension()) === ContainerFormat::Mp4;
        $removeOverlaps = Cast::toBool(
            $taskOptions[self::MP4_OVERLAP_REMOVAL] ?? self::DEFAULT_MP4_OVERLAP_REMOVAL,
            self::DEFAULT_MP4_OVERLAP_REMOVAL,
        );
        // At Wait When Unsure the video is embedded first and installed below, once the run knows
        // whether a clean removed a cue at exactly the Removal Score Threshold, as Clean Embedded
        // Subtitles does, so the same cleaner holds the same cue whichever task ran it.
        $installsAfter = $this->waitsWhenUnsure();
        $thresholdRemovals = [];
        $threshold = 0;
        $result = $this->subtitlesWorkflow->extractFixEmbed(
            $taskRunFile,
            $tracks,
            $planned,
            function (SubtitleTrack $track, string $text) use ($taskOptions, $oneCueAtATime, $removeOverlaps, $planned, &$thresholdRemovals, &$threshold): Result {
                $summary = SubtitleTrackSummary::of($track);
                $name = implode(', ', array_filter(['track ' . $summary->trackId, $summary->language], static fn(string $part): bool => $part !== ''));

                return $this->trackFixer->fix($track, $text, $taskOptions, $oneCueAtATime, $removeOverlaps, $planned?->holds($track), static function (array $removed, int $purgeThreshold) use ($name, &$thresholdRemovals, &$threshold): void {
                    $threshold = $purgeThreshold;
                    foreach ($removed as $cue) {
                        $thresholdRemovals[] = [...$cue, 'track' => $name];
                    }
                });
            },
            !$installsAfter,
            // SubFixer merges, splits, and retimes cues, so a check of the old timing no longer holds.
            retimes: true,
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            for ($cause = $result; $cause !== null; $cause = $cause->getCause()) {
                if ($cause->getFailureReason() === EmbeddedFixFailureReason::OverlapsRemain) {
                    return Result::invalidArgumentFailure(EmbeddedSubtitleFixer::OVERLAPS_REMAIN, LogLevel::Error)->withCause($result);
                }
                if ($cause->getFailureReason() === EmbeddedFixFailureReason::OverlapRemovalDisabled) {
                    return Result::invalidArgumentFailure(EmbeddedSubtitleFixer::OVERLAP_REMOVAL_DISABLED, LogLevel::Error)->withCause($result);
                }
            }
            return Result::commandFailure('Could not fix the subtitles')->withCause($result);
        }

        $outcome = $result->getValue();
        $reviewReason = null;
        if ($installsAfter && $outcome->embeddedFile !== null) {
            $reviewReason = $this->holdWhenUnsure(
                $taskRunFile,
                ThresholdRemovalWords::clause($thresholdRemovals, $threshold),
                'the fixed file waits',
            );
            $installed = $this->subtitlesWorkflow->finalize($taskRunFile, $tracks, $outcome->embeddedFile)->log($this->resultHandler, __METHOD__);
            if ($installed->isFailure()) {
                return Result::commandFailure('Could not fix the subtitles')->withCause($installed);
            }
        }
        foreach ($outcome->unchanged as $left) {
            $this->logger->verbose('Track ' . $left['track']->trackId . ' left as it is: ' . $left['reason'], LogCategory::forClass(self::CATEGORY));
        }
        if ($outcome->fixed === []) {
            return ItemResult::unchanged($selection->skip($this->nothingFixed($outcome)), $result->getMessage());
        }
        $report = $selection->report(SubtitleFixReport::of($outcome));

        if ($outcome->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build(),
                $result->getMessage(),
                LogLevel::Verbose,
            );
        }

        // The workflow installed the new version through the install choke point, which
        // recorded the replacement on the item, so no path is declared.
        $built = (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build();

        return Result::successWithObject($reviewReason === null ? $built : $built->needingALook($reviewReason));
    }

    /**
     * The reason a video whose selected tracks all stay as they were is left alone. Where every track
     * was left for one cause, that cause is the reason, and where the causes differ, the reason counts
     * the tracks and the causes, with a row of tags for each cause. A video with a track whose fix
     * would lose too many cues is blocked, because that track was not found in need of no fix.
     */
    private function nothingFixed(EmbeddedFixOutcome $outcome): TaskSkip
    {
        if ($outcome->unchanged === []) {
            return TaskSkip::of(self::NO_SRT_TRACK);
        }
        $notes = [];
        $needsALook = false;
        foreach (SubtitleFixReport::kept($outcome) as $label => $tags) {
            $count = count($tags->items);
            $cause = match ($label) {
                SubtitleFixReport::EMPTY          => $count === 1 ? TaskSkip::of(self::TRACK_EMPTY) : TaskSkip::of(self::TRACKS_EMPTY, count: $count),
                SubtitleFixReport::LOSES_TOO_MUCH => $count === 1 ? TaskSkip::of(self::TRACK_LOSES_TOO_MUCH) : TaskSkip::of(self::TRACKS_LOSE_TOO_MUCH, count: $count),
                default                           => $count === 1 ? TaskSkip::of(self::TRACK_NEEDS_NO_FIX) : TaskSkip::of(self::TRACKS_NEED_NO_FIX, count: $count),
            };
            $needsALook = $needsALook || $label === SubtitleFixReport::LOSES_TOO_MUCH;
            $notes[] = new SkipNote($cause->withDetail($tags), $tags);
        }

        return $needsALook
            ? TaskSkip::fromNotes(self::LEFT_NEEDING_A_LOOK, $notes, count: count($outcome->unchanged))
            : TaskSkip::fromNotes(self::LEFT_FOR_REASONS, $notes, count: count($outcome->unchanged));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        /** @var SubtitleTrackCollection|array<int, SubtitleTrack>|null $tracks */
        $tracks = $taskRunFile->getItemDataValue('tracks');
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
    }

    /**
     * The video's subtitle tracks: mkvmerge's for Matroska, and ffprobe's subtitle streams named
     * by the stored MediaInfo for any other container, numbered as each extractor numbers them.
     *
     * @return Result<SubtitleTrackCollection>
     */
    private function tracks(TaskRunFile $taskRunFile): Result
    {
        if (strtolower($taskRunFile->getExtension()) === 'mkv') {
            $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($metadata->isFailure()) {
                // A tool that cannot run is named in this failure's causes, which the file's report reads.
                return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
            }
            /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
            $data = $metadata->getValue();

            return $this->subtitleTrackProvider->getTrackCollection($taskRunFile->getRealPath(), $data)
                ->log($this->resultHandler, __METHOD__);
        }

        return $this->containerTracks->read($taskRunFile)->log($this->resultHandler, __METHOD__);
    }
}

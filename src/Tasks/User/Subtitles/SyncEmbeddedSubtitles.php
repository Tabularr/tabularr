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
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetiming;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Streaming\SourceProbe;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\BlockedReasons;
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
 * Retime Subtitle Files for the SRT tracks inside a video: each track is extracted, retimed
 * and put back in its own position with its own properties in one rewrite. With the Sync Method
 * Against the Audio each track is lined up with the audio of the video instead, and a track the
 * audio does not line up clearly is left as it was, with the reason in the report. An embedded
 * track is synced only when a person runs the task on it, because a track inside a video nearly
 * always matches it.
 *
 * The options are Retime Subtitle Files' schema and defaults, so a preset or a preview means
 * the same for a sidecar and an embedded track.
 *
 * Every track is retimed on the clock the player shows the video on, which counts from 0, as the
 * audio's speech profile and every preview do. mkvextract gives the times an MKV holds, which for
 * an MKV whose clock starts far from 0, as one cut out of a longer recording, are later by that
 * start, so such a track is moved to the player's clock before it is retimed and back after,
 * because mkvmerge writes the times it is given. A line that ends before the video starts plays
 * nowhere, and it is taken out as any sync takes out a line it moves before the start.
 */
#[Task(
    key: 'b3fc5052',
    label: 'Retime Embedded Subtitles',
    writesFiles: true,
    schedulable: Schedulable::NeedsAJudgment,
    triggerable : Triggerable::NeedsAJudgment,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'sync',
    ]),
    description: 'Every cue of the SRT tracks inside a video moves by an offset, their timing can be stretched to another frame rate, or each track is lined up with the audio of the video.',
    changeVerb: 'synced',
    icon: 'fa-hourglass-half',
    category: 'subtitles',
    defaults: [
        ...TrackTaskOption::DEFAULTS,
        'include_extensions' => ContainerFormat::EXTENSIONS,
        'skip_processed' => false,
        'check_file_use' => true,
        ...SubtitleSyncTaskOption::DEFAULTS,
    ],
    planClass: VideoSubtitlePlan::class,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    optionsSchema: [...TrackTaskOption::FIELDS, ...SubtitleSyncTaskOption::FIELDS],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
    ],
)]
class SyncEmbeddedSubtitles extends AbstractBatchProcessor
{
    use SkipsFilesOffThePlan;
    use SkipsMovedPlanTracks;
    use SkipsStaleMediaInfo;

    private const string CATEGORY = self::class;

    #[SkipReason(when: 'The *Subtitle Time Offset* is 0 and the *Subtitle Speed Change* is *No Change*, so every cue would stay where it is.')]
    private const string NO_CHANGE = 'No timing change';

    #[SkipReason(when: 'The video holds no subtitle track, as mkvmerge reads a Matroska file or ffprobe reads any other container.')]
    private const string NO_SUBTITLE_TRACK = 'No subtitle track';

    #[SkipReason(when: 'No SRT track of the video passes the *Tracks* options, or a run from *Edit Subtitles* planned none. The details list why each track was left out.')]
    private const string NO_TRACK_MATCHES = 'No subtitle track matches the *Tracks* options';

    #[SkipReason(when: 'None of the selected tracks is an SRT track the task can extract, such as a video whose only subtitles are ASS or PGS.')]
    private const string NO_SRT_TRACK = 'No SRT subtitle track';

    #[SkipReason(when: 'No selected SRT track holds a cue time, as an empty track does.')]
    private const string NO_TIMING = 'No cue timing';

    #[SkipReason(when: 'No selected track changed, because each came out with the cue times the video already holds.')]
    private const string SAME_AS_VIDEO = 'The new cue times are the same as in the video';

    #[SkipReason(when: 'The *Sync Method* is *Against the Audio*, and the audio could line up none of the selected tracks, for the one reason named, such as that it does not line the subtitle up clearly, or that the read of the audio was stopped. Nobody knows whether the tracks are in sync.', blocked: true)]
    private const string NOT_SYNCED_TO_SPEECH = 'Not synced to the audio, because {reason}';

    #[SkipReason(when: 'The *Sync Method* is *Against the Audio*, and the audio could line up none of the selected tracks for one reason whose figures differ, such as two tracks with too few spoken lines each. Nobody knows whether the tracks are in sync. The details list each track with its figure.', blocked: true)]
    private const string NO_TRACK_SYNCED_TO_SPEECH = 'No track synced to the audio';

    #[SkipReason(when: 'The *Sync Method* is *Against the Audio*, and the audio found every selected track that holds cues already in sync. The details list each track.')]
    private const string IN_SYNC_WITH_SPEECH = 'Every track is already in sync with the audio';

    #[SkipReason(when: 'No selected track changed, and the tracks were left for different reasons that need nothing from a person, such as one the audio found in sync and one that holds no cue time. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.')]
    private const string LEFT_FOR_REASONS = '{count} subtitles were left as they were, for {reasons} different reasons';

    #[SkipReason(when: 'The *Sync Method* is *Against the Audio*, no selected track changed, the tracks were left for different reasons, and the audio could not line up at least one of them, so nobody knows whether that track is in sync. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.', blocked: true)]
    private const string LEFT_NEEDING_A_LOOK = '{count} subtitles were left as they were, for {reasons} different reasons, and some need a look';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly SubtitlesWorkflow $subtitlesWorkflow,
        private readonly SubtitleTrackProvider $subtitleTrackProvider,
        private readonly MkvMergeProvider $mkvMergeProvider,
        private readonly SubtitleHelper $subtitleHelper,
        private readonly ContainerSubtitleTracks $containerTracks,
        private readonly LiveFileQuery $liveFileQuery,
        private readonly SubtitleRetimer $retimer,
        private readonly TaskRunOptions $taskOptions,
        private readonly VideoSubtitlePlanAdmission $planAdmission,
        private readonly SubtitleTrackSelectionFactory $trackSelection,
        private readonly SpeechSyncedTrack $speechTrack,
        private readonly SourceProbe $sourceProbe,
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
        $speech = SubtitleSyncTaskOption::againstTheSpeech($this->taskOptions);
        $changeResult = SubtitleSyncTaskOption::change($this->taskOptions)->log($this->resultHandler, __METHOD__);
        if ($changeResult->isFailure()) {
            return Result::invalidArgumentFailure('The sync options are not valid', LogLevel::Error)->withCause($changeResult);
        }
        $change = $changeResult->getValue();
        if ($change->isNoChange() && !$speech) {
            return ItemResult::skipped(TaskSkip::of(self::NO_CHANGE))->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $videoId = $taskRunFile->getMediaFileId();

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
            return ItemResult::skipped(TaskSkip::of(self::NO_SUBTITLE_TRACK))->withCategory(LogCategory::forClass(self::CATEGORY));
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

        // The workflow extracts, retimes and re-muxes the video from here on, so it is
        // claimed for the whole duration. A dry run never claims.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // mkvextract and mkvmerge work on the times the MKV holds, and ffmpeg on the player's clock.
        $startMs = strtolower($taskRunFile->getExtension()) === 'mkv' ? (int) round($this->sourceProbe->read($realPath)->shift() * 1000) : 0;
        /** @var list<SubtitleRetiming> $retimings */
        $retimings = [];
        /** @var list<SubtitleSyncChange> $changes */
        $changes = [];
        /** @var list<string> $weakMatches */
        $weakMatches = [];
        $result = $this->subtitlesWorkflow->extractFixEmbed(
            $taskRunFile,
            $tracks,
            $planned,
            function (SubtitleTrack $track, string $text) use ($taskRunFile, $change, $speech, $videoId, $planned, $startMs, &$retimings, &$changes, &$weakMatches): Result {
                $weakMatch = null;
                if ($startMs !== 0) {
                    $played = $this->retimer->retime($text, 'srt', SubtitleSyncChange::window($startMs, null))->log($this->resultHandler, __METHOD__);
                    if ($played->isFailure()) {
                        return SubtitleRetimer::trackResult($played);
                    }
                    $text = $played->getValue()->text;
                }
                if ($speech) {
                    $found = $this->speechTrack->change(
                        $videoId,
                        $track->getLanguage(),
                        $text,
                        SubtitleSyncTaskOption::audioStream($this->taskOptions),
                        SubtitleSyncTaskOption::speeds($this->taskOptions),
                        SubtitleSyncTaskOption::keepsEveryLine($this->taskOptions),
                        $planned?->lineOverrides($track) ?? [],
                    );
                    if (!is_array($found)) {
                        return $found;
                    }
                    [$change, $weakMatch] = $found;
                }
                $changes[] = $change;
                $retimed = $this->retimer->retime($text, 'srt', $change)->log($this->resultHandler, __METHOD__);
                $written = SubtitleRetimer::trackResult($retimed);
                if ($written->isSuccess() && $retimed->isSuccess()) {
                    $retimings[] = $retimed->getValue();
                    // The install reads the hold once every track is fixed, so a weak match sets it here.
                    if ($weakMatch !== null) {
                        $weakMatches[] = 'in track ' . ($track->getStreamOrder() ?? $track->getId()) . ', ' . $weakMatch;
                        $this->holdWhenUnsure($taskRunFile, $weakMatch, 'the synced file waits');
                    }
                }
                if ($startMs === 0 || !$written->isSuccess()) {
                    return $written;
                }
                $back = $this->retimer->retime($written->getValue(), 'srt', SubtitleSyncChange::window(-$startMs, null))->log($this->resultHandler, __METHOD__);

                return $back->isSuccess() ? Result::successWithString($back->getValue()->text) : SubtitleRetimer::trackResult($back);
            },
            retimes: true,
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Result::commandFailure('Could not sync the subtitles')->withCause($result);
        }

        $outcome = $result->getValue();
        foreach ($outcome->unchanged as $left) {
            $this->logger->verbose('Track ' . $left['track']->trackId . ' left as it is: ' . $left['reason'], LogCategory::forClass(self::CATEGORY));
        }
        $report = $selection->report(SubtitleSyncReport::of(count($changes) === 1 ? $changes[0] : $change, $retimings, $outcome->isDryRun(), $outcome->unchanged, $speech));

        if ($outcome->fixed === [] && in_array(SubtitleRetimer::EVERY_CUE_REMOVED, array_column($outcome->unchanged, 'reason'), true)) {
            return Result::invalidArgumentFailure(SubtitleRetimer::TOO_MANY_REMOVED . "\n" . SubtitleRetiming::EMPTIED, LogLevel::Error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($outcome->fixed === []) {
            return ItemResult::skipped($selection->skip(self::nothingSynced($outcome->unchanged, $speech)));
        }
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
        $reviewReason = $this->holdWhenUnsure($taskRunFile, $weakMatches === [] ? null : ListWords::joined($weakMatches), 'the synced file waits');

        return Result::successWithObject($reviewReason === null ? $built : $built->needingALook($reviewReason));
    }

    /**
     * The reason a video none of whose tracks changed gives. Where every track was left for one
     * cause, that cause is the reason, with the tracks as its tags. Where the causes differ, the
     * reason counts the tracks and the causes, with a row of tags for each cause, and the video is
     * blocked when the audio could not line up one of its tracks, because nobody knows whether that
     * track is in sync.
     *
     * An empty track and one whose text holds no cue time are one cause, because neither holds a cue
     * to move. A track the audio moved by nothing, so it came out as the video holds it, is in sync.
     * Two tracks the audio could not line up for one reason whose figures differ, such as their
     * counts of spoken lines, are one cause too, and each keeps a row with its own figure.
     *
     * @param list<array{track: SubtitleTrackSummary, reason: string}> $left
     */
    private static function nothingSynced(array $left, bool $speech): TaskSkip
    {
        if ($left === []) {
            return TaskSkip::of(self::NO_SRT_TRACK);
        }
        $groups = [];
        foreach ($left as ['track' => $track, 'reason' => $reason]) {
            $reason = match (true) {
                $reason === SubtitlesWorkflow::TRACK_IS_EMPTY => SubtitleRetimer::NO_TIMING,
                $speech && $reason === SubtitlesWorkflow::SAME_AS_VIDEO => SpeechSyncedTrack::IN_SYNC,
                default => $reason,
            };
            // The words before the first figure name the cause, as in "because the subtitle has 3 spoken lines".
            $groups[substr($reason, 0, strcspn($reason, '0123456789'))][$reason][] = $track;
        }
        $notes = [];
        $needsALook = false;
        foreach ($groups as $reasons) {
            $first = (string) array_key_first($reasons);
            $cause = match ($first) {
                SubtitleRetimer::NO_TIMING        => TaskSkip::of(self::NO_TIMING),
                SubtitlesWorkflow::SAME_AS_VIDEO  => TaskSkip::of(self::SAME_AS_VIDEO),
                SpeechSyncedTrack::IN_SYNC        => TaskSkip::of(self::IN_SYNC_WITH_SPEECH),
                default => count($groups) === 1 && count($reasons) > 1
                    ? TaskSkip::of(self::NO_TRACK_SYNCED_TO_SPEECH)
                    : TaskSkip::of(self::NOT_SYNCED_TO_SPEECH, reason: SpeechSyncedTrack::whyNotSynced($first)),
            };
            $needsALook = $needsALook || BlockedReasons::contain(self::class, $cause->reason);
            // A cause that heads the report says why in full, so its tags are only named Not synced there.
            $saysWhy = str_starts_with($cause->reason, SpeechSyncedTrack::NOT_SYNCED);
            foreach ($reasons as $reason => $tracks) {
                $notes[] = new SkipNote(
                    $cause->withDetail(SubtitleSyncReport::leftDetail($saysWhy ? 'Not synced' : (string) $reason, $tracks)),
                    SubtitleSyncReport::leftDetail((string) $reason, $tracks),
                );
            }
        }

        return $needsALook
            ? TaskSkip::fromNotes(self::LEFT_NEEDING_A_LOOK, $notes, count: count($left))
            : TaskSkip::fromNotes(self::LEFT_FOR_REASONS, $notes, count: count($left));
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

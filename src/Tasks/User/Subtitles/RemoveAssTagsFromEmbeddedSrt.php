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
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Conversion\AssSrtTextConverter;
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
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SkipsMovedPlanTracks;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackTaskOption;

/**
 * Removes ASS overrides from SRT tracks through the shared subtitle rewrite workflow.
 * MP4 text muxing consumes ASS overrides, so the default extensions exclude the MP4 family.
 */
#[Task(
    key: 'f57a4307',
    label: 'Remove ASS Tags from Embedded SRT',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'Its rule for each tag is fixed, and ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ' has no step that shows the tags it removed, so the output holds no choice a person could correct there.',
    ]),
    description: 'ASS tags in embedded SRT tracks are translated to SRT formatting or removed. Overlapping positioned cues become one cue.',
    icon: 'fa-text-slash',
    category: 'subtitles',
    defaults: [...TrackTaskOption::DEFAULTS, 'include_extensions' => ['mkv'], 'skip_processed' => false, 'check_file_use' => true],
    planClass: VideoSubtitlePlan::class,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    notice: AssSrtReport::NOTICE,
    optionsSchema: TrackTaskOption::FIELDS,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
    ],
)]
class RemoveAssTagsFromEmbeddedSrt extends AbstractBatchProcessor
{
    use SkipsFilesOffThePlan;
    use SkipsMovedPlanTracks;
    use SkipsStaleMediaInfo;

    private const string CATEGORY = self::class;

    #[SkipReason(when: 'The video holds no subtitle track, as mkvmerge reads a Matroska file or ffprobe reads any other container.')]
    private const string NO_SUBTITLE_TRACK = 'No subtitle track';

    #[SkipReason(when: 'No SRT track of the video passes the *Tracks* options, or a run from *Edit Subtitles* planned none. The details list why each track was left out.')]
    private const string NO_TRACK_MATCHES = 'No subtitle track matches the *Tracks* options';

    #[SkipReason(when: 'None of the selected tracks is an SRT track the task can extract, such as a video whose only subtitles are ASS or PGS.')]
    private const string NO_SRT_TRACK = 'No SRT subtitle track';

    #[SkipReason(when: 'No selected SRT track holds an ASS tag, so every track would come out as it is.')]
    private const string NO_ASS_TAGS = 'No ASS tags';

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
        private readonly AssSrtTextConverter                $converter,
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

        // The workflow extracts, fixes and re-muxes the video from here on, so it is
        // claimed for the whole duration. A dry run never claims.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $conversions = [];
        $result = $this->subtitlesWorkflow->extractFixEmbed(
            $taskRunFile,
            $tracks,
            $planned,
            function (SubtitleTrack $track, string $text) use (&$conversions): Result {
                $converted = $this->converter->convert($text)->log($this->resultHandler, __METHOD__);
                if ($converted->isFailure()) {
                    return Result::parsingFailure('Could not remove ASS tags')->withCause($converted);
                }
                $output = $converted->getValue();
                if ($output->conversion->changed()) {
                    $conversions[] = $output->conversion;
                }
                return $output->trackResult();
            },
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Result::commandFailure('Could not remove ASS tags from the subtitles')->withCause($result);
        }

        $outcome = $result->getValue();
        foreach ($outcome->unchanged as $left) {
            $this->logger->verbose('Track ' . $left['track']->trackId . ' left as it is: ' . $left['reason'], LogCategory::forClass(self::CATEGORY));
        }
        $report = $selection->report(AssSrtReport::of($conversions, $outcome->isDryRun()));

        if ($outcome->fixed === []) {
            $skip = $outcome->unchanged === [] ? TaskSkip::of(self::NO_SRT_TRACK) : TaskSkip::of(self::NO_ASS_TAGS);
            return ItemResult::skipped($selection->skip($skip));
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
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build(),
        );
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

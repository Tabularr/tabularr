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
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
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
use App\Tasks\Contracts\TrackReplacement;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SkipsMovedPlanTracks;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackTaskOption;

/** @return Result<null> */
#[Task(
    key          : '4f522198',
    label        : 'Convert VTT Subtitles to SRT Tracks',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It converts each VTT track to SRT by one fixed rule, so the output holds no choice a person could correct.',
    ]),
    description  : 'Embedded VTT subtitle tracks are converted to SRT.',
    changeVerb   : 'converted',
    icon         : 'fa-align-left',
    category     : 'subtitles',
    defaults     : [
        ...TrackTaskOption::DEFAULTS,
        'include_extensions' => ContainerFormat::EXTENSIONS,
        'languages'           => self::DEFAULT_LANGUAGES,
        'clean_subtitle_text' => self::DEFAULT_CLEAN_SUBTITLE_TEXT,
        'cleaning_languages'        => SubtitleCleaningOptions::DEFAULT_LANGUAGES,
    ],
    optionsSchema: [
        [
            'key'         => 'languages',
            'heading'     => 'Tracks',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Track Languages to Convert',
            'description' => 'Only subtitle tracks in these languages are converted. en covers every English track, and en-US only US English. Some releases tag English tracks enm, Middle English, which en does not cover, so enm is listed on its own.',
        ],
        ...TrackTaskOption::FIELDS,
        [
            'key'         => 'clean_subtitle_text',
            'type'        => 'checkbox',
            'label'       => self::CLEAN_OPTION_LABEL,
            'description' => 'Each converted track is also cleaned as Clean Subtitle Files cleans a file, which removes ads and repairs broken text, and so is every SRT or ASS track of the same video in Track Languages to Convert. A video with no VTT track to convert is left as it is.',
            'heading'     => 'Cleaning',
            'folded'      => true,
        ],
        [...SubtitleCleaningTaskOption::FIELD, 'heading' => 'Cleaning', 'folded' => true, 'depends_on' => 'clean_subtitle_text'],
    ],
    // Edit Subtitles replaces the run-wide Tracks selection with each video's planned tracks.
    planClass    : VideoSubtitlePlan::class,
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        ToolFiles::WEBVTT_IN_MKV => [ExternalTool::Ffmpeg],
    ],
    removesTracks: true,
    replacesTracksWith: TrackReplacement::VttWithSrtTracks,
)]
class ConvertVttToSrt extends AbstractBatchProcessor
{
    use SkipsFilesOffThePlan;
    use SkipsMovedPlanTracks;
    use SkipsStaleMediaInfo;
    use SkipsVideosTheConversionLeft;

    #[SkipReason(when: 'No track changes, and the one ASS track *Clean Subtitles After Conversion* reads uses positioning, animation, or a style of its own, and cleaning changes nothing in it.')]
    private const string TRACK_STYLED = '1 ASS subtitle is styled';

    #[SkipReason(when: 'No track changes, and this many ASS tracks *Clean Subtitles After Conversion* reads use positioning, animation, or a style of their own, and cleaning changes nothing in them.')]
    private const string TRACKS_STYLED = '{count} ASS subtitles are styled';

    /** @var list<string> */
    public const array DEFAULT_LANGUAGES = ['en', 'enm'];

    /** Cleaning is what the Clean tasks are named for, so a conversion cleans only when a person turns it on. */
    public const bool DEFAULT_CLEAN_SUBTITLE_TEXT = false;

    public const string CLEAN_OPTION_LABEL = 'Clean Subtitles After Conversion';

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        private readonly SubtitlesWorkflow                 $subtitlesWorkflow,
        private readonly SubtitleTrackProvider             $subtitleTrackProvider,
        private readonly MkvMergeProvider                  $mkvMergeProvider,
        private readonly SubtitleHelper                    $subtitleHelper,
        private readonly ContainerSubtitleTracks $containerTracks,
        private readonly LiveFileQuery                     $liveFileQuery,
        private readonly TaskRunOptions                    $taskRunOptions,
        private readonly VideoSubtitlePlanAdmission $planAdmission,
        private readonly LanguageMatcher $languageMatcher,
        private readonly LanguageUtils $languageUtils,
        private readonly SubtitleTrackSelectionFactory $trackSelection,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $languages = $this->languages();

        $where = SqlFragment::merge(
            '',
            SqlFragment::raw(<<<SQL
            (
                mt.codec_id IN ('D_WEBVTT/SUBTITLES', 'S_TEXT/WEBVTT', 'S_WEBVTT', 'V_WEBVTT')
                OR UPPER(mt.format) = 'WEBVTT'
              )
              AND
            SQL),
            $this->languageMatcher->sqlCondition('mt.language', 'mt.language_normalized', $languages, $allocator),
        );

        return $this->liveFileQuery->select($this->liveFileQuery->hasTrack('mediainfo_text_tracks', 'mt', $where), $allocator);
    }

    /**
     * The one language list this task uses.
     *
     * It feeds the SQL prefilter above, which decides which files are looked at, and the
     * per-file track filter below. They have to be the same list. A prefilter that only
     * ever returns English files makes asking for any other language find nothing while
     * looking like a clean run.
     *
     * @return list<string>
     */
    private function languages(): array
    {
        return $this->taskRunOptions->getStringList('languages', self::DEFAULT_LANGUAGES);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $refusal = $this->planAdmission->refusal($taskRunFile->getRealPath());
        if ($refusal !== null) {
            return $this->planSkip($refusal, $taskRunFile->getRealPath(), LogCategory::forClass(self::class));
        }

        $isMkv = strtolower($taskRunFile->getExtension()) === 'mkv';
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()) . ' isMkv=' . ($isMkv ? '1' : '0'), LogCategory::forClass(self::class));

        if ($isMkv) {
            $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($metadata->isFailure()) {
                // A tool that cannot run is named in this failure's causes, which the file's report reads.
                return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
            }
            /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
            $data = $metadata->getValue();
            $getTracksResult = $this->subtitleTrackProvider->getTrackCollection($taskRunFile->getRealPath(), $data)
                ->log($this->resultHandler, __METHOD__);
            if ($getTracksResult->isFailure()) {
                return Result::dependencyFailure(ConvertAssToSrt::FAILED_TRACKS)->withCause($getTracksResult);
            }
            /** @var \App\MediaProcessing\Subtitles\SubtitleTrackCollection $tracks */
            $tracks = $getTracksResult->getValue();
        } else {
            $readResult = $this->containerTracks->read($taskRunFile)->log($this->resultHandler, __METHOD__);
            $staleSkip = $this->staleMediaInfoSkip($readResult, $taskRunFile->getRealPath(), LogCategory::forClass(self::class));
            if ($staleSkip !== null) {
                return $staleSkip;
            }
            if ($readResult->isFailure()) {
                return Result::dependencyFailure(ConvertAssToSrt::FAILED_TRACKS)->withCause($readResult);
            }
            /** @var \App\MediaProcessing\Subtitles\SubtitleTrackCollection $tracks */
            $tracks = $readResult->getValue();
        }

        if ($tracks->isEmpty()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_SUBTITLE_TRACK), 'No subtitles found.');
        }

        if ($this->planAdmission->tracksMoved($taskRunFile->getRealPath(), $tracks)) {
            return $this->trackMovedSkip($taskRunFile->getRealPath(), LogCategory::forClass(self::class));
        }
        $planned = $this->planAdmission->plannedTracks($taskRunFile->getRealPath());
        $clean = Cast::toBool($this->taskRunOptions->get('clean_subtitle_text', self::DEFAULT_CLEAN_SUBTITLE_TEXT), self::DEFAULT_CLEAN_SUBTITLE_TEXT);
        // Clean Subtitles After Conversion also picks the video's other cleanable subtitles, to
        // clean them beside the conversion, and their notes say so.
        $selection = $this->trackSelection->select($tracks, $planned, $this->languages(), ['vtt'], cleanFormats: $clean ? SubtitleFormat::cleanableExtensions() : [], cleanOption: self::CLEAN_OPTION_LABEL);
        $tracks = $selection->tracks;
        if ($tracks->isEmpty()) {
            return ItemResult::unchanged($selection->skip(TaskSkip::of(self::NO_TRACK_MATCHES)));
        }
        $wanted = $planned !== null ? 'planned' : SubtitleConversionReport::languageNames($this->languageUtils, $this->languages());

        // The check runs whatever the search mode, because the query selects the video
        // and the Tracks options can still leave out every VTT track. Cleaning runs only
        // beside a conversion, so a video left with SRT tracks alone is not opened.
        if ($planned === null) {
            $filters = ['language' => $this->languages(), 'ext' => ['vtt']];
            if (!$this->subtitleTrackProvider->hasTracks($tracks, $filters)) {
                return ItemResult::unchanged($this->trackSelection->withoutConversion($selection, self::nothingToConvert($wanted, 'VTT'))->skip(TaskSkip::of(self::NO_TRACK_TO_CONVERT, tracks: trim($wanted . ' VTT'))), 'Skipping. No ' . $wanted . ' VTT subtitles found.');
            }
        }

        $taskRunFile->setItemDataValue('tracks', $tracks);

        // Matching VTT tracks exist and the convert and embed workflow is about to run
        // against the file, so it is claimed for the whole duration. A dry run never
        // claims, because the helper is a no-op there.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // The language list is the task's own. Left unpassed, the pipeline re-filtered
        // on a hardcoded `eng|en`, so the field said which tracks are converted and
        // then decided nothing past the database prefilter.
        $result = $this->subtitlesWorkflow->extractConvertCleanEmbed(
            $taskRunFile,
            $tracks,
            'vtt',
            'srt',
            langToClean: $this->languages(),
            options: SubtitleCleaningTaskOption::optionsFrom($this->taskRunOptions),
            clean: $clean,
            planned: $planned,
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Result::commandFailure(ConvertAssToSrt::FAILED_CONVERSION)->withCause($result);
        }

        $conversion = $result->getValue();
        if (!$conversion->hasChanges()) {
            $left = SubtitleConversionReport::firstLeft($conversion) === null ? $this->trackSelection->withoutConversion($selection, self::nothingToConvert($wanted, 'VTT')) : $selection;

            return ItemResult::unchanged($left->skip($this->nothingConverted($conversion, 'VTT', trim($wanted . ' VTT'))), $result->getMessage());
        }
        $report = $selection->report(SubtitleConversionReport::of($conversion, 'vtt', 'srt'));

        // A dry run reports the tracks a real run would convert, so the monitor can show
        // them before the video is re-muxed.
        if ($conversion->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report($report)
                    ->build(),
                $result->getMessage(),
                LogLevel::Verbose,
            );
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report($report)
                ->build(),
        );
    }

    /** A styled track in a VTT run is an ASS track Clean Subtitles After Conversion reads and does not change. */
    private function styledSkip(int $count): TaskSkip
    {
        return $count === 1 ? TaskSkip::of(self::TRACK_STYLED) : TaskSkip::of(self::TRACKS_STYLED, count: $count);
    }

    /**
     * A conversion replaces each track and adds none, so the workflow never leaves a track for
     * having its SRT track, and the reason falls back to the one for nothing to convert.
     */
    private function alreadyAddedSkip(int $count, string $tracks): TaskSkip
    {
        return TaskSkip::of(self::NO_TRACK_TO_CONVERT, tracks: $tracks);
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        /** @var \App\MediaProcessing\Subtitles\SubtitleTrackCollection|array<int, \App\MediaProcessing\Subtitles\SubtitleTrack>|null $tracks */
        $tracks = $taskRunFile->getItemDataValue('tracks');
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
    }
}

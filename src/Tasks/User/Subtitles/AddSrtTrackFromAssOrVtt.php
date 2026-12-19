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
use App\MediaProcessing\Subtitles\Conversion\AddedSrtTrackName;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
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
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackTaskOption;

/**
 * Adds an SRT track converted from each chosen ASS or VTT track inside a video, right after the
 * track it was converted from, which stays as it was, with its flags. It converts as Convert
 * Embedded ASS to SRT and Convert Embedded VTT to SRT do, through
 * {@see SubtitlesWorkflow::extractConvertAddBeside()}, for a player or a TV that shows SRT and
 * not ASS or VTT, while a player that shows the original keeps it.
 *
 * The new track takes the source track's language and flags, a title from
 * {@see AddedSrtTrackName}, and no Default flag, so a player shows what it showed before. Use as
 * Default Track moves the source track's Default flag to it. A source track whose SRT track is
 * already in the video, found by the title and the language this run would give it, is left
 * with a reason, so a second run adds nothing twice.
 */
#[Task(
    key          : 'b8e4abd5',
    label        : 'Add SRT Track from ASS or VTT',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It converts each ASS or VTT track to SRT by one fixed rule and keeps every track of the video, so the output holds no choice a person could correct.',
    ]),
    description  : 'An SRT track converted from each ASS or VTT subtitle track inside a video is added beside it, and the ASS or VTT track is kept as it is.',
    changeVerb   : 'edited',
    icon         : 'fa-circle-plus',
    category     : 'subtitles',
    defaults     : [
        ...TrackTaskOption::DEFAULTS,
        'include_extensions'  => ContainerFormat::EXTENSIONS,
        'languages'           => ConvertAssToSrt::DEFAULT_LANGUAGES,
        'convert_styled'      => ConvertAssToSrt::DEFAULT_CONVERT_STYLED,
        'clean_subtitle_text' => ConvertAssToSrt::DEFAULT_CLEAN_SUBTITLE_TEXT,
        'cleaning_languages'  => SubtitleCleaningOptions::DEFAULT_LANGUAGES,
        'make_default'        => self::DEFAULT_MAKE_DEFAULT,
    ],
    optionsSchema: [
        [
            'key'         => 'languages',
            'heading'     => 'Tracks',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Track Languages to Convert',
            'description' => 'Only ASS and VTT tracks in these languages get an SRT track. en covers every English track, and en-US only US English. Some releases tag English tracks enm, Middle English, which en does not cover, so enm is listed on its own.',
        ],
        ...TrackTaskOption::FIELDS,
        [
            'key'         => 'convert_styled',
            'type'        => 'checkbox',
            'label'       => ConvertAssToSrt::STYLED_OPTION_LABEL,
            'description' => 'ASS tracks with positioning, animation, or custom styles get an SRT track too. They are left out by default because SRT keeps none of it, so signs and karaoke lose their placement and effects in the SRT track.',
        ],
        [
            'key'         => 'clean_subtitle_text',
            'type'        => 'checkbox',
            'label'       => ConvertAssToSrt::CLEAN_OPTION_LABEL,
            'description' => 'Each new SRT track is also cleaned as Clean Subtitle Files cleans a file, which removes ads and repairs broken text. The ASS and VTT tracks and every other track stay as they are.',
            'heading'     => 'Cleaning',
            'folded'      => true,
        ],
        [...SubtitleCleaningTaskOption::FIELD, 'heading' => 'Cleaning', 'folded' => true, 'depends_on' => 'clean_subtitle_text'],
        [
            'key'         => 'make_default',
            'type'        => 'checkbox',
            'label'       => 'Use as Default Track',
            'description' => 'A new SRT track takes the Default flag of the track it was converted from, which gives it up, so a player that shows the Default subtitle shows the SRT track.',
            'folded'      => true,
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    notice: [
        'message' => 'Each SRT track is converted from an ASS or VTT track, and the ASS or VTT track and every other track are kept as they are.',
        'type' => 'info',
    ],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        'An ASS track the converter cannot read' => [ExternalTool::Ffmpeg],
        ToolFiles::WEBVTT_IN_MKV => [ExternalTool::Ffmpeg],
    ],
)]
class AddSrtTrackFromAssOrVtt extends AbstractBatchProcessor
{
    use SkipsStaleMediaInfo;
    use SkipsVideosTheConversionLeft;

    /** A new track is not the Default, so a player shows what it showed before. */
    public const bool DEFAULT_MAKE_DEFAULT = false;

    #[SkipReason(when: 'No track gets an SRT track, and the one ASS track uses positioning, animation, or a style of its own, which SRT cannot keep, with *Convert Styled ASS Tracks* off.')]
    private const string TRACK_STYLED = '1 ASS subtitle is styled; Convert Styled ASS Tracks is off';

    #[SkipReason(when: 'No track gets an SRT track, and this many ASS tracks use positioning, animation, or a style of their own, which SRT cannot keep, with *Convert Styled ASS Tracks* off.')]
    private const string TRACKS_STYLED = '{count} ASS subtitles are styled; Convert Styled ASS Tracks is off';

    #[SkipReason(when: 'The one ASS or VTT track already has the SRT track an earlier run added beside it, an SRT track with the language and the title this run would give it.')]
    private const string TRACK_ALREADY_ADDED = '1 subtitle already has its SRT track';

    #[SkipReason(when: 'Every ASS or VTT track the run chose already has the SRT track an earlier run added beside it, an SRT track with the language and the title this run would give it.')]
    private const string TRACKS_ALREADY_ADDED = '{count} subtitles already have their SRT tracks';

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
        private readonly TaskRunOptions $taskRunOptions,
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

    /** A run reads only the videos whose MediaInfo lists an ASS or VTT track in a chosen language. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $where = SqlFragment::merge(
            '',
            SqlFragment::raw(<<<SQL
            (
                mt.codec_id IN ('S_TEXT/SSA', 'S_TEXT/ASS', 'S_SSA', 'S_ASS', 'D_WEBVTT/SUBTITLES', 'S_TEXT/WEBVTT', 'S_WEBVTT', 'V_WEBVTT')
                OR UPPER(mt.format) IN ('ASS', 'SSA', 'WEBVTT')
              )
              AND
            SQL),
            $this->languageMatcher->sqlCondition('mt.language', 'mt.language_normalized', $this->languages(), $allocator),
        );

        return $this->liveFileQuery->select($this->liveFileQuery->hasTrack('mediainfo_text_tracks', 'mt', $where), $allocator);
    }

    /**
     * The one language list this task uses, for the search above and for each video's tracks, so
     * the two never disagree.
     *
     * @return list<string>
     */
    private function languages(): array
    {
        return $this->taskRunOptions->getStringList('languages', ConvertAssToSrt::DEFAULT_LANGUAGES);
    }

    /** @return Result<mixed> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $tracksResult = $this->tracks($taskRunFile);
        $stale = $this->staleMediaInfoSkip($tracksResult, $taskRunFile->getRealPath(), LogCategory::forClass(self::class));
        if ($stale !== null) {
            return $stale;
        }
        if ($tracksResult->isFailure()) {
            return Result::dependencyFailure(ConvertAssToSrt::FAILED_TRACKS)->withCause($tracksResult);
        }
        $tracks = $tracksResult->getValue();
        if ($tracks->isEmpty()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_SUBTITLE_TRACK), 'No subtitles found.');
        }

        $selection = $this->trackSelection->select($tracks, null, $this->languages(), SubtitleFormat::convertsToSrtExtensions());
        if ($selection->tracks->isEmpty()) {
            return ItemResult::unchanged($selection->skip(TaskSkip::of(self::NO_TRACK_MATCHES)));
        }
        $wanted = trim(SubtitleConversionReport::languageNames($this->languageUtils, $this->languages()) . ' ASS or VTT');
        if (!$this->subtitleTrackProvider->hasTracks($selection->tracks, ['language' => $this->languages(), 'ext' => SubtitleFormat::convertsToSrtExtensions()])) {
            return ItemResult::unchanged($selection->skip(TaskSkip::of(self::NO_TRACK_TO_CONVERT, tracks: $wanted)), 'Skipping. No ' . $wanted . ' subtitles found.');
        }

        // A source whose SRT track an earlier run added is left out before anything is extracted.
        $already = [];
        $sources = [];
        foreach ($selection->tracks as $track) {
            if (in_array($track->getExtension(), SubtitleFormat::convertsToSrtExtensions(), true) && AddedSrtTrackName::alreadyIn($track, SubtitleFormat::fromExtension($track->getExtension())->label(), $tracks)) {
                $already[] = ['track' => SubtitleTrackSummary::of($track), 'reason' => TrackLeftReason::AlreadyAdded];
                continue;
            }
            $sources[] = $track;
        }
        $sources = new SubtitleTrackCollection($sources);
        $taskRunFile->setItemDataValue('tracks', $sources);

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $processResult = $this->subtitlesWorkflow->extractConvertAddBeside(
            $taskRunFile,
            $sources,
            SubtitleFormat::convertsToSrtExtensions(),
            $this->languages(),
            convertStyledAss: Cast::toBool($this->taskRunOptions->get('convert_styled', ConvertAssToSrt::DEFAULT_CONVERT_STYLED), ConvertAssToSrt::DEFAULT_CONVERT_STYLED),
            clean: Cast::toBool($this->taskRunOptions->get('clean_subtitle_text', ConvertAssToSrt::DEFAULT_CLEAN_SUBTITLE_TEXT), ConvertAssToSrt::DEFAULT_CLEAN_SUBTITLE_TEXT),
            options: SubtitleCleaningTaskOption::optionsFrom($this->taskRunOptions),
            takesDefault: Cast::toBool($this->taskRunOptions->get('make_default', self::DEFAULT_MAKE_DEFAULT), self::DEFAULT_MAKE_DEFAULT),
        )->log($this->resultHandler, __METHOD__);
        if ($processResult->isFailure()) {
            return Result::commandFailure(ConvertAssToSrt::FAILED_CONVERSION)->withCause($processResult);
        }

        $conversion = $processResult->getValue()->withLeft($already);
        if (!$conversion->hasChanges()) {
            return ItemResult::unchanged($selection->skip($this->nothingConverted($conversion, 'ASS or VTT', $wanted)), $processResult->getMessage());
        }
        $report = $selection->report(SubtitleConversionReport::added($conversion));
        if ($conversion->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build(), $processResult->getMessage(), LogLevel::Verbose);
        }
        $this->logger->info('New file: ' . LogText::path($taskRunFile->getEffectivePath()), LogCategory::forClass(self::class));

        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        /** @var SubtitleTrackCollection|null $tracks */
        $tracks = $taskRunFile->getItemDataValue('tracks');
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
    }

    private function styledSkip(int $count): TaskSkip
    {
        return $count === 1 ? TaskSkip::of(self::TRACK_STYLED) : TaskSkip::of(self::TRACKS_STYLED, count: $count);
    }

    private function alreadyAddedSkip(int $count, string $tracks): TaskSkip
    {
        return $count === 1 ? TaskSkip::of(self::TRACK_ALREADY_ADDED) : TaskSkip::of(self::TRACKS_ALREADY_ADDED, count: $count);
    }

    /**
     * The video's subtitle tracks: an MKV's as mkvmerge reads them, and any other video's as
     * {@see ContainerSubtitleTracks} reads them.
     *
     * @return Result<SubtitleTrackCollection>
     */
    private function tracks(TaskRunFile $taskRunFile): Result
    {
        if (strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return $this->containerTracks->read($taskRunFile)->log($this->resultHandler, __METHOD__);
        }
        $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            // A tool that cannot run is named in this failure's causes, which the file's report reads.
            return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
        }
        /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
        $data = $metadata->getValue();

        return $this->subtitleTrackProvider->getTrackCollection($taskRunFile->getRealPath(), $data)->log($this->resultHandler, __METHOD__);
    }
}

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
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReportDetail;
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
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackTaskOption;

/** @return Result<null> */
#[Task(
    key          : 'bc92b037',
    label        : 'Trim Embedded Subtitles to Video Duration',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It trims the cues at the end of the video, a time it measures rather than guesses, and ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ' has no step that trims and edits no embedded track by hand, so no editor opens on it.',
    ]),
    description  : 'Embedded subtitle cues that extend past the video duration in MKV files are trimmed.',
    icon         : 'fa-crop-simple',
    category     : 'subtitles',
    defaults     : [
        ...TrackTaskOption::DEFAULTS,
        'include_extensions'     => self::DEFAULT_TARGET_EXTS,
        'languages'        => self::DEFAULT_LANGUAGES,
        'subtitle_formats' => self::DEFAULT_SUBTITLE_FORMATS,
    ],
    optionsSchema: [
        [
            'key'         => 'languages',
            'heading'     => 'Tracks',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Track Languages to Trim',
            'description' => 'Only subtitle tracks in these languages are trimmed. en covers every English track, and en-US only US English. Some releases tag English tracks enm, Middle English, which en does not cover, so enm is listed on its own.',
        ],
        [
            'key'         => 'subtitle_formats',
            'heading'     => 'Tracks',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleFormat,
            'label'       => 'Subtitle Formats to Trim',
            'description' => 'Only subtitle tracks in these formats are trimmed. They are text formats, because an image format has no timing lines to trim.',
        ],
        ...TrackTaskOption::FIELDS,
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
    ],
)]
class TrimSubtitlesToVideoDuration extends AbstractBatchProcessor
{
    /**
     * mkvmerge re-embeds the trimmed tracks and writes only Matroska.
     *
     * @var list<string>
     */
    public const array DEFAULT_TARGET_EXTS = ['mkv'];

    /** @var list<string> */
    public const array DEFAULT_LANGUAGES = ['en', 'enm'];

    /** @var list<string> */
    public const array DEFAULT_SUBTITLE_FORMATS = ['srt', 'ass'];

    #[SkipReason(when: 'The file is not an MKV, because the trimmed tracks go back in with mkvmerge, which writes Matroska only.', blocked: true)]
    private const string NOT_MKV = 'This task trims subtitles in MKV files only. Convert this video to MKV first';

    #[SkipReason(when: 'The video holds no subtitle track, as mkvmerge reads it.')]
    private const string NO_SUBTITLE_TRACK = 'No subtitle track';

    #[SkipReason(when: 'No track of the video passes the *Tracks* options. The details list why each track was left out.')]
    private const string NO_TRACK_MATCHES = 'No subtitle track matches the *Tracks* options';

    #[SkipReason(when: 'No selected track is in a language of *Track Languages to Trim* and a format of *Subtitle Formats to Trim*. The reason names them, such as English SRT or ASS.')]
    private const string NO_TRACK_IN_SCOPE = 'No {tracks} subtitle';

    #[SkipReason(when: 'The one track the options select has no cue that runs past the end of the video.')]
    private const string TRACK_WITHIN_DURATION = '1 subtitle already ends before the video ends';

    #[SkipReason(when: 'None of the tracks the options select has a cue that runs past the end of the video.')]
    private const string TRACKS_WITHIN_DURATION = '{count} subtitles already end before the video ends';

    #[SkipReason(when: 'No track runs past the video, and one extracts as an empty file.')]
    private const string TRACK_EMPTY = '1 subtitle is empty';

    #[SkipReason(when: 'No track runs past the video, and this many extract as empty files.')]
    private const string TRACKS_EMPTY = '{count} subtitles are empty';

    #[SkipReason(when: 'No track the options select could be extracted as a subtitle the trim reads.')]
    private const string NOTHING_TO_TRIM = 'No {tracks} subtitle to trim';

    #[SkipReason(when: 'No track runs past the video, and the tracks were left for different reasons, such as one that ends before the video ends and one that is empty. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.')]
    private const string LEFT_FOR_REASONS = '{count} subtitles were left as they were, for {reasons} different reasons';

    public function __construct(
        Config                $config,
        LoggerInterface       $logger,
        ResultHandler         $resultHandler,
        private readonly SubtitlesWorkflow     $subtitlesWorkflow,
        private readonly SubtitleTrackProvider $subtitleTrackProvider,
        private readonly MkvMergeProvider      $mkvMergeProvider,
        private readonly SubtitleHelper        $subtitleHelper,
        private readonly TaskRunOptions        $taskRunOptions,
        private readonly LanguageUtils         $languageUtils,
        private readonly SubtitleTrackSelectionFactory $trackSelection,
        private readonly LanguageMatcher       $languageMatcher,
        private readonly LiveFileQuery         $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The live files with a subtitle track in one of the languages and formats to trim.
     *
     * A format matches through the codec ids the per-file check reads as that format. A track
     * with no stored codec id keeps its file, so the mkvmerge read in processItem() decides it.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $codecIds = SubtitleFormat::codecIdsResolvingTo($this->formats());
        $format = $codecIds === []
            ? SqlFragment::raw('1 = 0')
            : SqlFragment::merge(
                '',
                SqlFragment::raw('(mt.codec_id IS NULL OR '),
                SqlFragment::inList('UPPER(TRIM(mt.codec_id))', $codecIds, $allocator),
                SqlFragment::raw(')'),
            );
        $track = SqlFragment::merge(
            ' AND ',
            $format,
            $this->languageMatcher->sqlCondition('mt.language', 'mt.language_normalized', $this->languages(), $allocator),
        );

        return $this->liveFileQuery->select(SqlFragment::merge(
            '',
            SqlFragment::raw('EXISTS (SELECT 1 FROM mediainfo_text_tracks mt WHERE mt.media_file_id = mf.id AND '),
            $track,
            SqlFragment::raw(')'),
        ), $allocator);
    }

    /**
     * The one language list the query and the per-file check both use.
     *
     * @return list<string>
     */
    private function languages(): array
    {
        return $this->taskRunOptions->getStringList('languages', self::DEFAULT_LANGUAGES);
    }

    /**
     * The one format list the query and the per-file check both use.
     *
     * @return list<string>
     */
    private function formats(): array
    {
        return $this->taskRunOptions->getStringList('subtitle_formats', self::DEFAULT_SUBTITLE_FORMATS);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        if (strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return $this->skippedItem(TaskSkip::of(self::NOT_MKV), LogCategory::forClass(self::class));
        }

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
            return Result::parsingFailure('Could not read the subtitle tracks')->withCause($getTracksResult);
        }
        $tracks = $getTracksResult->getValue();

        $taskRunFile->setItemDataValue('tracks', $tracks);

        if ($tracks->isEmpty()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_SUBTITLE_TRACK));
        }

        $filters = [
            'language' => $this->languages(),
            'ext'      => $this->formats(),
        ];
        $selection = $this->trackSelection->select($tracks, languages: $filters['language'], formats: $filters['ext']);
        $tracks = $selection->tracks;
        if ($tracks->isEmpty()) {
            return ItemResult::unchanged($selection->skip(TaskSkip::of(self::NO_TRACK_MATCHES)));
        }
        if (!$this->subtitleTrackProvider->hasTracks($tracks, $filters)) {
            return ItemResult::unchanged($selection->skip(TaskSkip::of(
                self::NO_TRACK_IN_SCOPE,
                tracks: SubtitleConversionReport::scope($this->languageUtils, $filters['language'], $filters['ext']),
            )));
        }

        $videoDuration = $this->getVideoDuration($data);
        if ($videoDuration === null) {
            return Result::invalidMetadataFailure("Could not read the video's duration");
        }

        // Matching tracks exist and the extract, trim and embed workflow is about to run
        // against the MKV, so it is claimed for the whole duration. A dry run never claims,
        // because the helper is a no-op there.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $extractTrimEmbedResult = $this->subtitlesWorkflow->extractTrimEmbed($taskRunFile, $tracks, $videoDuration, $filters['ext'], $filters['language'], finalize: true)
            ->log($this->resultHandler, __METHOD__);
        if ($extractTrimEmbedResult->isFailure()) {
            return Result::commandFailure('Could not trim the subtitles')->withCause($extractTrimEmbedResult);
        }
        $trim = $extractTrimEmbedResult->getValue();
        if ($trim->trimmed === []) {
            $scope = SubtitleConversionReport::scope($this->languageUtils, $filters['language'], $filters['ext']);
            return ItemResult::unchanged($selection->skip($this->nothingTrimmed($trim, $scope)), $extractTrimEmbedResult->getMessage());
        }
        $report = $selection->report(SubtitleTrimReport::of($trim, $videoDuration, ''));
        $builder = (new ProcessOutcomeBuilder())->report($report);
        if ($trim->dryRun) {
            $builder->markWouldChange();
        } else {
            $builder->markChanged();
        }
        return Result::successWithObject($builder->build());
    }

    /**
     * The reason a video none of whose tracks runs past its end gives. Where every track left gives
     * the same cause, that cause is the reason, with the tracks as its tags, and where some tracks
     * end before the video ends and others are empty, the reason counts the tracks and the causes,
     * with a row of tags for each cause.
     */
    private function nothingTrimmed(SubtitleTrimOutcome $trim, string $scope): TaskSkip
    {
        $within = count($trim->withinDuration);
        $empty = count($trim->empty);
        $causes = [];
        if ($within > 0) {
            $causes[] = $within === 1 ? TaskSkip::of(self::TRACK_WITHIN_DURATION) : TaskSkip::of(self::TRACKS_WITHIN_DURATION, count: $within);
        }
        if ($empty > 0) {
            $causes[] = $empty === 1 ? TaskSkip::of(self::TRACK_EMPTY) : TaskSkip::of(self::TRACKS_EMPTY, count: $empty);
        }
        if ($causes === []) {
            return TaskSkip::of(self::NOTHING_TO_TRIM, tracks: $scope);
        }
        // keptDetails() gives one row of tags for each cause, in the same order as the causes.
        $notes = array_map(
            static fn(TaskSkip $cause, FileReportDetail $tags): SkipNote => new SkipNote($cause->withDetail($tags), $tags),
            $causes,
            SubtitleTrimReport::keptDetails($trim),
        );

        return TaskSkip::fromNotes(self::LEFT_FOR_REASONS, $notes, count: $within + $empty);
    }

    /** @param array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>, container?: array{properties: array{duration: float}}} $jsonData */
    private function getVideoDuration(array $jsonData): ?float
    {
        foreach ($jsonData['tracks'] ?? [] as $track) {
            if (($track['type'] ?? '') !== 'video') {
                continue;
            }

            $props = $track['properties'] ?? [];

            // tag_duration from the statistics is preferred, being the most accurate for a
            // video track.
            if (isset($props['tag_duration']) && preg_match('/^(\d{2}):(\d{2}):(\d{2})\.(\d{9})$/', (string) $props['tag_duration'], $m)) {
                $hours = (int) $m[1];
                $minutes = (int) $m[2];
                $seconds = (int) $m[3];
                $nanos = (int) $m[4];

                return $hours * 3600 + $minutes * 60 + $seconds + $nanos / 1_000_000_000.0;
            }

            // The first fallback is another duration field in the properties, which is
            // sometimes present.
            if (isset($props['duration'])) {
                // This is usually in nanoseconds too.
                return (float) $props['duration'] / 1_000_000_000.0;
            }
        }

        // The last fallback is the container-level duration, also in nanoseconds.
        if (isset($jsonData['container']['properties']['duration'])) {
            return (float) $jsonData['container']['properties']['duration'] / 1_000_000_000.0;
        }

        return null;
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $tracks = $taskRunFile->getItemDataValue('tracks');
        /** @var \App\MediaProcessing\Subtitles\SubtitleTrackCollection $tracks */
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
    }
}

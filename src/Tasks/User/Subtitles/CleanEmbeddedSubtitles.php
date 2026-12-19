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
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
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
    key: 'd306d14d',
    label: 'Clean Embedded Subtitles',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'clean',
    ]),
    description: 'Ads and credits are removed from the subtitle tracks inside videos, and their text is corrected.',
    icon: 'fa-broom-ball',
    category: 'subtitles',
    defaults: [
        ...TrackTaskOption::DEFAULTS,
        'include_extensions' => ContainerFormat::EXTENSIONS,
        'subtitle_formats' => self::DEFAULT_SUBTITLE_FORMATS,
        'skip_processed' => false,
        'check_file_use' => true,
        'cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES,
        ...SubtitleCleaningOptions::CORRECTION_DEFAULTS,
        ...SubtitleCleaningOptions::ADVERTISEMENT_DEFAULTS,
        ...SubtitleCleaningOptions::REGEX_CATEGORY_DEFAULTS,
    ],
    optionsSchema: [
        [...SubtitleCleaningTaskOption::FIELD, 'heading' => 'Tracks'],
        [
            'key' => 'subtitle_formats',
            'heading' => 'Tracks',
            'type' => 'tag-input',
            'suggest' => ValueCatalog::SubtitleFormat,
            'label' => 'Subtitle Formats to Clean',
            'description' => 'Only embedded subtitle tracks of these types are cleaned.',
        ],
        ...TrackTaskOption::FIELDS,
        ...SubtitleCleaningTaskOption::CORRECTION_FIELDS,
        ...SubtitleCleaningTaskOption::REGEX_CATEGORY_FIELDS,
    ],
    // Edit Subtitles names the tracks to clean in each video. The plan replaces the
    // track selection, and the cleaning language selection and the type list still apply.
    planClass: VideoSubtitlePlan::class,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
    ],
)]
class CleanEmbeddedSubtitles extends AbstractBatchProcessor
{
    use SkipsFilesOffThePlan;
    use SkipsMovedPlanTracks;
    use SkipsStaleMediaInfo;

    /** @var list<string> */
    public const array DEFAULT_SUBTITLE_FORMATS = ['srt', 'ass'];

    #[SkipReason(when: 'The video holds no subtitle track, as mkvmerge reads a Matroska file or ffprobe reads any other container.')]
    private const string NO_SUBTITLE_TRACK = 'No subtitle track';

    #[SkipReason(when: 'No track of the video passes the *Tracks* options, or a run from *Edit Subtitles* planned none. The details list why each track was left out.')]
    private const string NO_TRACK_MATCHES = 'No subtitle track matches the *Tracks* options';

    #[SkipReason(when: 'A run outside Query mode finds no selected track in a language of *Subtitle Languages to Clean* and of a type in *Subtitle Formats to Clean*. The reason names them, such as English SRT or ASS.')]
    private const string NO_TRACK_IN_SCOPE = 'No {tracks} subtitle';

    #[SkipReason(when: 'No selected track is in a language of *Subtitle Languages to Clean* and of a type in *Subtitle Formats to Clean* when the tracks are extracted. A run in Query mode reports this one, and a run from Edit Subtitles names the planned tracks.')]
    private const string NOTHING_TO_CLEAN = 'No {tracks} subtitle to clean';

    #[SkipReason(when: 'Every cue of the one track the run would clean scores as an ad, so cleaning would delete them all. The track stays as it is, since the patterns are more likely wrong for it.', blocked: true)]
    private const string TRACK_EVERY_CUE_AN_AD = '1 subtitle would lose every cue';

    #[SkipReason(when: 'No selected track changes, and in this many every cue scores as an ad, so cleaning would delete them all. They stay as they are, and the details name each track and why it stays.', blocked: true)]
    private const string TRACKS_EVERY_CUE_AN_AD = '{count} subtitles would lose every cue';

    #[SkipReason(when: 'No selected track changes, and one extracts as an empty file. The details name each track and why it stays.')]
    private const string TRACK_EMPTY = '1 subtitle is empty';

    #[SkipReason(when: 'No selected track changes, and this many extract as empty files. The details name each track and why it stays.')]
    private const string TRACKS_EMPTY = '{count} subtitles are empty';

    #[SkipReason(when: 'The one track cleaning changes comes out byte for byte as the video already holds it, so the video is not rewritten.')]
    private const string TRACK_SAME_AS_VIDEO = '1 subtitle is the same as in the video';

    #[SkipReason(when: 'Every track cleaning changes comes out byte for byte as the video already holds it, so the video is not rewritten.')]
    private const string TRACKS_SAME_AS_VIDEO = '{count} subtitles are the same as in the video';

    #[SkipReason(when: 'No selected track changes, and the language tag of one is outside *Subtitle Languages to Clean*. The details name each track and why it stays.')]
    private const string TRACK_OUTSIDE_LANGUAGES = '1 subtitle is outside *Subtitle Languages to Clean*';

    #[SkipReason(when: 'No selected track changes, and the language tags of this many are outside *Subtitle Languages to Clean*. The details name each track and why it stays.')]
    private const string TRACKS_OUTSIDE_LANGUAGES = '{count} subtitles are outside *Subtitle Languages to Clean*';

    #[SkipReason(when: 'Cleaning the one selected track removes no cue and corrects no text. A change only to line endings or the byte order mark does not count.')]
    private const string TRACK_ALREADY_CLEAN = '1 subtitle is already clean';

    #[SkipReason(when: 'Cleaning removes no cue and corrects no text in any selected track. A change only to line endings or the byte order mark does not count.')]
    private const string TRACKS_ALREADY_CLEAN = '{count} subtitles are already clean';

    #[SkipReason(when: 'No selected track changes, and the tracks were left for different reasons, such as one that is empty and one that is already clean. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.')]
    private const string LEFT_FOR_REASONS = '{count} subtitles were left as they were, for {reasons} different reasons';

    #[SkipReason(when: 'No selected track changes, the tracks were left for different reasons, and cleaning would delete every cue of one of them, which a person looks at. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.', blocked: true)]
    private const string LEFT_NEEDING_A_LOOK = '{count} subtitles were left as they were, for {reasons} different reasons, and some need a look';

    private readonly SubtitlesWorkflow $subtitlesWorkflow;

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        SubtitlesWorkflow                 $subtitleWorkflow,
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
        $this->subtitlesWorkflow = $subtitleWorkflow;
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

        $selection = $this->resolveSubtitleLanguages();
        $languages = $selection === [] ? SqlFragment::raw('1 = 1') : $this->languageMatcher->sqlCondition(
            'mt.language',
            'mt.language_normalized',
            $selection,
            $allocator,
        );

        $where = SqlFragment::merge(
            '',
            SqlFragment::raw(
                <<<SQL
            (
                mt.codec_id IN ('S_TEXT/SSA', 'S_TEXT/ASS', 'S_SSA', 'S_ASS', 'S_TEXT/UTF8', 'S_TEXT/ASCII')
                OR UPPER(mt.codec_id) = 'TX3G'
                OR UPPER(mt.format) IN ('ASS', 'SSA', 'UTF-8', 'UTF8', 'SUBRIP', 'TIMED TEXT')
              )
              AND
            SQL,
            ),
            $languages,
        );

        return $this->liveFileQuery->select($this->liveFileQuery->hasTrack('mediainfo_text_tracks', 'mt', $where), $allocator);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $originalPath = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($originalPath), LogCategory::forClass(self::class));

        $refusal = $this->planAdmission->refusal($originalPath);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $originalPath, LogCategory::forClass(self::class));
        }
        $subtitleLanguages = $this->resolveSubtitleLanguages();
        $subtitleTypes = $this->resolveSubtitleTypes();
        $isMkv = strtolower($taskRunFile->getExtension()) === 'mkv';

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
                return Result::dependencyFailure('Could not read the subtitle tracks')->withCause($getTracksResult);
            }
            /** @var \App\MediaProcessing\Subtitles\SubtitleTrackCollection $tracks */
            $tracks = $getTracksResult->getValue();
        } else {
            $readResult = $this->containerTracks->read($taskRunFile)->log($this->resultHandler, __METHOD__);
            $staleSkip = $this->staleMediaInfoSkip($readResult, $originalPath, LogCategory::forClass(self::class));
            if ($staleSkip !== null) {
                return $staleSkip;
            }
            if ($readResult->isFailure()) {
                return Result::dependencyFailure('Could not read the subtitle tracks')->withCause($readResult);
            }
            /** @var \App\MediaProcessing\Subtitles\SubtitleTrackCollection $tracks */
            $tracks = $readResult->getValue();
        }

        if ($tracks->isEmpty()) {
            $this->logger->verbose('No subtitle tracks are found, so there is nothing to clean.');
            return ItemResult::unchanged(TaskSkip::of(self::NO_SUBTITLE_TRACK));
        }

        if ($this->planAdmission->tracksMoved($originalPath, $tracks)) {
            return $this->trackMovedSkip($originalPath, LogCategory::forClass(self::class));
        }
        $planned = $this->planAdmission->plannedTracks($originalPath);
        $selection = $this->trackSelection->select($tracks, $planned, $subtitleLanguages, $subtitleTypes);
        $tracks = $selection->tracks;
        if ($tracks->isEmpty()) {
            return ItemResult::unchanged($selection->skip(TaskSkip::of(self::NO_TRACK_MATCHES)));
        }

        if ($planned === null && !$this->shouldSkipFiltering()) {
            $filters = ['ext' => $subtitleTypes];
            if ($subtitleLanguages !== []) {
                $filters['language'] = $subtitleLanguages;
            }
            if (!$this->subtitleTrackProvider->hasTracks($tracks, $filters)) {
                $this->logger->verbose('No subtitle tracks match the filters, so there is nothing to clean.');
                return ItemResult::unchanged($selection->skip(TaskSkip::of(
                    self::NO_TRACK_IN_SCOPE,
                    tracks: SubtitleConversionReport::scope($this->languageUtils, $subtitleLanguages, $subtitleTypes),
                )));
            }
        }

        $taskRunFile->setItemDataValue('tracks', $tracks);

        // Matching tracks exist and the extract, clean and embed workflow is about to run
        // against the video, so it is claimed for the whole duration. A dry run never
        // claims, because the helper is a no-op there.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // Track selection and the cleaner use the same language option. At Wait When Unsure the
        // video is embedded first and installed below, once the run knows whether it is unsure.
        $cleaningOptions = SubtitleCleaningTaskOption::optionsFrom($this->taskRunOptions);
        $installsAfter = $this->waitsWhenUnsure();
        $result = $this->subtitlesWorkflow->extractCleanEmbed(
            $taskRunFile,
            $tracks,
            $subtitleTypes,
            $subtitleLanguages,
            $cleaningOptions,
            $planned,
            !$installsAfter,
        )->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            return Result::commandFailure('Could not clean the subtitles')->withCause($result);
        }
        $outcome = $result->getValue();
        $reviewReason = null;
        if ($installsAfter && $outcome->embeddedFile !== null) {
            $reviewReason = $this->holdWhenUnsure(
                $taskRunFile,
                ThresholdRemovalWords::clause($outcome->thresholdRemovals, $cleaningOptions->purgeThreshold),
                'the cleaned file waits',
            );
            $installed = $this->subtitlesWorkflow->finalize($taskRunFile, $tracks, $outcome->embeddedFile)->log($this->resultHandler, __METHOD__);
            if ($installed->isFailure()) {
                return Result::commandFailure('Could not clean the subtitles')->withCause($installed);
            }
        }
        if (!$outcome->hasChanges()) {
            $scope = $planned !== null
                ? 'planned ' . SubtitleConversionReport::scope($this->languageUtils, [], $subtitleTypes)
                : SubtitleConversionReport::scope($this->languageUtils, $subtitleLanguages, $subtitleTypes);
            return ItemResult::unchanged($selection->skip($this->nothingCleaned($outcome, $scope)), $result->getMessage());
        }
        // The subtitle workflow installed the new version through the install choke point,
        // which recorded the replacement, and any [CMvN] rename, on the item. The
        // reconciler derives the lineage from it, so no path is declared.
        $builder = (new ProcessOutcomeBuilder())->report($selection->report(SubtitleConversionReport::of($outcome, '', '')));
        if ($outcome->isDryRun()) {
            $builder->markWouldChange();
        } else {
            $builder->markChanged()->markNeedsUpdate();
        }
        $built = $builder->build();

        return Result::successWithObject($reviewReason === null ? $built : $built->needingALook($reviewReason));
    }

    /**
     * The reason a video whose selected tracks all stay as they were is left alone. Where every
     * track left gives the same cause, that cause is the reason, with the tracks as its tags, and
     * where the tracks give different causes, the reason counts the tracks and the causes, with a
     * row of tags for each cause. A file with a track of ads alone stays blocked under the count,
     * because a person looks at it.
     */
    private function nothingCleaned(SubtitleConversionOutcome $outcome, string $scope): TaskSkip
    {
        $notes = SubtitleConversionReport::leftNotes($outcome, static fn(TrackLeftReason $reason, int $count): TaskSkip => match ($reason) {
            TrackLeftReason::EveryCueIsAnAd => $count === 1 ? TaskSkip::of(self::TRACK_EVERY_CUE_AN_AD) : TaskSkip::of(self::TRACKS_EVERY_CUE_AN_AD, count: $count),
            TrackLeftReason::Empty => $count === 1 ? TaskSkip::of(self::TRACK_EMPTY) : TaskSkip::of(self::TRACKS_EMPTY, count: $count),
            TrackLeftReason::SameAsVideo => $count === 1 ? TaskSkip::of(self::TRACK_SAME_AS_VIDEO) : TaskSkip::of(self::TRACKS_SAME_AS_VIDEO, count: $count),
            TrackLeftReason::OutsideCleaningLanguages => $count === 1 ? TaskSkip::of(self::TRACK_OUTSIDE_LANGUAGES) : TaskSkip::of(self::TRACKS_OUTSIDE_LANGUAGES, count: $count),
            // A clean converts and adds nothing, so the conversion reasons never reach this task.
            TrackLeftReason::AlreadyClean, TrackLeftReason::ConversionFailed, TrackLeftReason::Styled, TrackLeftReason::AlreadyAdded
                => $count === 1 ? TaskSkip::of(self::TRACK_ALREADY_CLEAN) : TaskSkip::of(self::TRACKS_ALREADY_CLEAN, count: $count),
        });
        if ($notes === []) {
            return TaskSkip::of(self::NOTHING_TO_CLEAN, tracks: $scope);
        }

        return array_any($notes, static fn(SkipNote $note): bool => BlockedReasons::contain(self::class, $note->cause->reason))
            ? TaskSkip::fromNotes(self::LEFT_NEEDING_A_LOOK, $notes, count: count($outcome->left))
            : TaskSkip::fromNotes(self::LEFT_FOR_REASONS, $notes, count: count($outcome->left));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        /** @var \App\MediaProcessing\Subtitles\SubtitleTrackCollection|array<int, \App\MediaProcessing\Subtitles\SubtitleTrack>|null $tracks */
        $tracks = $taskRunFile->getItemDataValue('tracks');
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
    }

    /**
     * Reads the same language selection used by the cleaner, including an empty list for every language.
     *
     * @return list<string>
     */
    private function resolveSubtitleLanguages(): array
    {
        return SubtitleCleaningTaskOption::optionsFrom($this->taskRunOptions)->languages;
    }

    /**
     * @return list<string>
     */
    private function resolveSubtitleTypes(): array
    {
        return $this->taskRunOptions->getStringList('subtitle_formats', self::DEFAULT_SUBTITLE_FORMATS);
    }
}

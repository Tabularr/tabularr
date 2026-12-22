<?php

declare(strict_types=1);

namespace App\Tasks\User\Audio;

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
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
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
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\ChosenItemsPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\TrackRemoval\ChosenTracks;
use App\Tasks\TrackRemoval\TrackRemovalReport;
use App\Tasks\User\Subtitles\SubtitleConversionReport;

/** Removes unwanted audio languages while preserving the container and at least one audio track. */
#[Task(
    key: '3bb18fdb',
    label: 'Remove Audio in Other Languages',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::ChooseItems, [
        'label' => 'Keep Tracks', 'item' => 'track', 'items' => 'tracks', 'orders' => false,
        'kept' => 'Kept when you apply', 'left' => 'Removed when you apply',
    ]),
    planClass: ChosenItemsPlan::class,
    description: 'Audio tracks in languages other than the ones to keep, English by default, are removed from MKV, MP4, M4V, and MOV files. Each file keeps its container and at least one audio track.',
    notice: [
        'message' => 'A video is never left without audio. A run on a library or a folder leaves out a video whose every audio track would be removed, and a run that names the video skips it.',
        'type' => 'info',
    ],
    icon: 'fa-volume-off',
    category: 'audio',
    changeVerb: 'edited',
    defaults: [
        // A run on a folder never hands it the music beside the videos.
        'include_extensions' => ['@video'],
        'languages_to_keep' => self::DEFAULT_LANGUAGES_TO_KEEP,
        'remove_untagged' => self::DEFAULT_REMOVE_UNTAGGED,
    ],
    optionsSchema: [
        [
            'key' => 'languages_to_keep',
            'type' => 'tag-input',
            'suggest' => ValueCatalog::AudioLanguage,
            'label' => 'Audio Languages to Keep',
            'description' => 'Every audio track tagged with another language is removed. en covers every English track, and en-US only US English. Some releases tag English tracks enm, Middle English, which en does not cover, so enm is listed on its own. A blank list means the default of en, enm, and mul.',
        ],
        [
            'key' => 'remove_untagged',
            'type' => 'checkbox',
            'label' => 'Remove Undetermined Audio',
            'description' => 'Audio tracks with an undetermined language (UND), including missing language tags, are removed. These tracks are kept by default.',
        ],
    ],
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        ToolFiles::MP4_M4V_MOV => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    removesTracks: true,
)]
class RemoveNonEnglishAudio extends AbstractBatchProcessor
{
    /**
     * A track with no tag, or tagged `und`, is decided by `remove_untagged` before this list is
     * read, so the list holds no `und`, which would change nothing.
     *
     * @var list<string>
     */
    public const array DEFAULT_LANGUAGES_TO_KEEP = ['en', 'enm', 'mul'];

    public const bool DEFAULT_REMOVE_UNTAGGED = false;

    #[SkipReason(when: 'Every audio track is in *Audio Languages to Keep*.')]
    private const string NOTHING_OUTSIDE = 'Every audio track is in {languages}';

    #[SkipReason(when: 'Every audio track is in *Audio Languages to Keep* or has no language tag, and *Remove Undetermined Audio* is off, so the untagged tracks stay.')]
    private const string NOTHING_OUTSIDE_OR_UNTAGGED = 'Every audio track is in {languages} or has no language tag';

    #[SkipReason(when: 'Every audio track outside the languages to keep is one a person chose to keep in Keep Tracks on the staged output of an earlier run.')]
    private const string EVERY_REMOVAL_KEPT = 'Every audio track these options would remove is one you chose to keep';

    #[SkipReason(when: 'MediaInfo lists no audio track in the file.')]
    private const string NO_AUDIO = 'The file has no audio tracks';

    #[SkipReason(when: 'The file has a track to remove, and is in a container the task cannot rewrite, such as AVI or WebM.', blocked: true)]
    private const string OTHER_CONTAINER = 'Audio tracks are removed from MKV, MP4, M4V, and MOV files only. Convert this video to MKV first';

    #[SkipReason(when: 'Every audio track would go, at least one of them tagged, and the task never leaves a file without audio.')]
    private const string NO_AUDIO_LEFT = "No audio tracks would remain. Add one of this file's languages to *Audio Languages to Keep*";

    #[SkipReason(when: 'Every audio track is undetermined and *Remove Undetermined Audio* is on, so every one would go.')]
    private const string ONLY_UNDETERMINED = 'No audio tracks would remain. Every track is undetermined and *Remove Undetermined Audio* is on';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MediaInfoService $mediaInfoService,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly LanguageUtils $languageUtils,
        private readonly TrackRemovalWriter $removalWriter,
        private readonly LanguageMatcher $languageMatcher,
        private readonly LiveFileQuery $liveFileQuery,
        private readonly TaskPlanRegistry $taskPlans,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The videos with a stored audio track {@see processItem()} removes and one it keeps. A
     * video whose every track would go is left out, and processItem() still refuses one a run
     * names directly.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $where = SqlFragment::merge(
            ' AND ',
            self::anyAudioTrack($this->removedTrack($allocator)),
            self::anyAudioTrack(SqlFragment::merge('', SqlFragment::raw('NOT '), $this->removedTrack($allocator))),
        );

        return $this->liveFileQuery->select($where, $allocator);
    }

    /**
     * Whether processItem() removes the track `ma`, never NULL, so its negation is the kept
     * track. The language is trimmed as the record's is, so a tag with a stray tab matches alike.
     */
    private function removedTrack(SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $untagged = LiveFileQuery::untaggedLanguage('ma.language');
        $kept = $this->languageMatcher->sqlCondition(LiveFileQuery::trimmed('ma.language'), 'ma.language_normalized', $this->languagesToKeep(), $allocator);
        $open = $this->removeUntagged() ? "({$untagged} OR COALESCE(" : "(NOT ({$untagged}) AND COALESCE(";

        return SqlFragment::merge('', SqlFragment::raw($open), $kept, SqlFragment::raw(', 0) = 0)'));
    }

    private static function anyAudioTrack(SqlFragment $condition): SqlFragment
    {
        return SqlFragment::merge(
            '',
            SqlFragment::raw('EXISTS (SELECT 1 FROM mediainfo_audio_tracks ma WHERE ma.media_file_id = mf.id AND '),
            $condition,
            SqlFragment::raw(')'),
        );
    }

    /** @return list<string> */
    private function languagesToKeep(): array
    {
        return $this->taskRunOptions->getStringList('languages_to_keep', self::DEFAULT_LANGUAGES_TO_KEEP);
    }

    private function removeUntagged(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('remove_untagged', self::DEFAULT_REMOVE_UNTAGGED), self::DEFAULT_REMOVE_UNTAGGED);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $mediaInfoResult = $this->mediaInfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediaInfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediaInfoResult);
        }

        $tracks = $mediaInfoResult->getValue()->audioTracks;
        $languagesToKeep = $this->languagesToKeep();
        $removeUntagged = $this->removeUntagged();
        if ($tracks === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_AUDIO));
        }
        $removedTracks = [];
        $becauses = [];
        $keptByPerson = [];
        $removedTagged = false;
        $untaggedKept = false;
        foreach ($tracks as $track) {
            $language = strtolower(trim((string) $track->language));
            $untagged = in_array($language, ['und', '', 'null'], true);
            if ($untagged ? $removeUntagged : !$this->languageMatcher->matches($language, $languagesToKeep)) {
                // A track the person kept in Keep Tracks on an earlier output stays.
                if (ChosenTracks::kept($this->taskPlans, $taskRunFile->getRealPath(), $track)) {
                    $keptByPerson[] = $track;
                    continue;
                }
                $removedTracks[] = $track;
                $becauses[] = $untagged ? NameMark::fromStars('it has no language tag and *Remove Undetermined Audio* is on') : NameMark::fromStars('its language is not in *Audio Languages to Keep*');
                $removedTagged = $removedTagged || !$untagged;
            }
            $untaggedKept = $untaggedKept || ($untagged && !$removeUntagged);
        }
        if ($removedTracks === [] && $keptByPerson !== []) {
            return ItemResult::unchanged(TaskSkip::of(self::EVERY_REMOVAL_KEPT));
        }
        if ($removedTracks === []) {
            $languages = SubtitleConversionReport::languageNames($this->languageUtils, $languagesToKeep);

            return ItemResult::unchanged($untaggedKept
                ? TaskSkip::of(self::NOTHING_OUTSIDE_OR_UNTAGGED, languages: $languages)
                : TaskSkip::of(self::NOTHING_OUTSIDE, languages: $languages));
        }

        $container = strtolower($taskRunFile->getExtension());
        if (!VideoContainers::has(VideoContainers::REWRITE_TRACKS, $container)) {
            return $this->skippedItem(TaskSkip::of(self::OTHER_CONTAINER), LogCategory::forClass(self::class));
        }
        if (count($removedTracks) === count($tracks)) {
            return $this->skippedItem(
                $removedTagged ? TaskSkip::of(self::NO_AUDIO_LEFT) : TaskSkip::of(self::ONLY_UNDETERMINED),
                LogCategory::forClass(self::class),
            );
        }

        $ids = array_map(static fn(MediaInfoAudio $track): ?int => $track->streamOrder, $removedTracks);
        if (!TrackRemovalWriter::hasValidOrders($ids)) {
            return Result::invalidMetadataFailure(
                'An audio track to remove has no valid stream order',
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->runOptions->isDryRun()) {
            // A MOV whose copy would lose a language is skipped with the reason, as the real run skips it.
            $checked = $this->removalWriter->checkInADryRun($taskRunFile, 'audio', $ids)->log($this->resultHandler, __METHOD__);
            if ($checked->isFailure()) {
                return Result::commandFailure('Could not remove the audio tracks', $checked->getLogLevel())->withCause($checked);
            }

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(TrackRemovalReport::build($this->languageUtils, $removedTracks, true, 'audio'))
                    ->build(),
                'Would remove audio tracks.',
                LogLevel::Verbose,
            );
        }

        $claim = $this->claimFileForMutation($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $removeResult = $this->removalWriter->remove($taskRunFile, 'audio', $ids)
            ->log($this->resultHandler, __METHOD__);
        if ($removeResult->isFailureOrNoOp()) {
            return Result::commandFailure('Could not remove the audio tracks')->withCause($removeResult);
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report(ChosenTracks::reportOf($this->languageUtils, TrackRemovalReport::build($this->languageUtils, $removedTracks, false, 'audio'), $removedTracks, $becauses, $keptByPerson))
                ->build(),
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->removalWriter->cleanup();
    }
}

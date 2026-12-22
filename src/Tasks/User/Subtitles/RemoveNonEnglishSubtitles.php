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
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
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
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\ChosenItemsPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\TrackRemoval\ChosenTracks;
use App\Tasks\TrackRemoval\TrackRemovalReport;

/** @return Result<null> */
#[Task(
    key          : '5cf91dee',
    label        : 'Remove Subtitles in Other Languages',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::ChooseItems, [
        'label' => 'Keep Tracks', 'item' => 'track', 'items' => 'tracks', 'orders' => false,
        'kept' => 'Kept when you apply', 'left' => 'Removed when you apply',
    ]),
    planClass: ChosenItemsPlan::class,
    description  : 'Subtitle tracks in languages other than the ones to keep, English by default, are removed from MKV, MP4, M4V, and MOV files. Each file keeps its container.',
    icon         : 'fa-comment-dots',
    category     : 'subtitles',
    changeVerb   : 'edited',
    defaults     : [
        'include_extensions' => ['@video'],
        'languages_to_keep' => self::DEFAULT_LANGUAGES_TO_KEEP,
        'keep_forced'       => self::DEFAULT_KEEP_FORCED,
        'remove_untagged'   => self::DEFAULT_REMOVE_UNTAGGED,
    ],
    optionsSchema: [
        [
            'key'         => 'languages_to_keep',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Subtitle Languages to Keep',
            'description' => 'Every subtitle track tagged with another language is removed. en covers every English track, and en-US only US English. Some releases tag English tracks enm, Middle English, which en does not cover, so enm is listed on its own.',
        ],
        [
            'key'         => 'keep_forced',
            'type'        => 'checkbox',
            'label'       => 'Keep Forced Subtitles',
            'description' => 'A forced track is kept in any language, because it translates the signs and foreign lines of the audio.',
        ],
        [
            'key'         => 'remove_untagged',
            'type'        => 'checkbox',
            'label'       => 'Remove Undetermined Subtitles',
            'description' => 'Subtitle tracks with an undetermined language (UND), including missing language tags, are removed. These tracks are kept by default.',
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    notice: [
        'message' => 'A file can be left with no subtitle tracks when none match the keep rules.',
        'type' => 'warning',
    ],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        ToolFiles::MP4_M4V_MOV => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    removesTracks: true,
)]
class RemoveNonEnglishSubtitles extends AbstractBatchProcessor
{
    /**
     * A track with no tag, or tagged `und`, is decided by `remove_untagged` before this list is
     * read, so the list holds no `und`, which would change nothing.
     *
     * @var list<string>
     */
    public const array DEFAULT_LANGUAGES_TO_KEEP = ['en', 'enm', 'mul'];

    public const bool DEFAULT_KEEP_FORCED = false;

    public const bool DEFAULT_REMOVE_UNTAGGED = false;

    #[SkipReason(when: 'Every subtitle track is in a language of *Subtitle Languages to Keep*.')]
    private const string NOTHING_TO_REMOVE = 'Every subtitle track is in {languages}';

    #[SkipReason(when: 'Every subtitle track is in a language of *Subtitle Languages to Keep*, or is kept by *Keep Forced Subtitles* or by *Remove Undetermined Subtitles* being off, and at least one is kept by those options. The details name the tracks they kept.')]
    private const string NOTHING_TO_REMOVE_OR_KEPT = 'Every subtitle track is in {languages} or is kept for the reason listed below';

    #[SkipReason(when: 'Every subtitle track outside the languages to keep is one a person chose to keep in Keep Tracks on the staged output of an earlier run.')]
    private const string EVERY_REMOVAL_KEPT = 'Every subtitle track these options would remove is one you chose to keep';

    #[SkipReason(when: 'MediaInfo lists no subtitle track in the file.')]
    private const string NO_SUBTITLES = 'The file has no subtitle tracks';

    #[SkipReason(when: 'A track would be removed, and the file is not an MKV, MP4, M4V, or MOV, such as an AVI, which only a conversion to MKV could keep.', blocked: true)]
    private const string UNSUPPORTED_CONTAINER = 'Subtitle tracks are removed from MKV, MP4, M4V, and MOV files only. Convert this video to MKV first';

    /**
     * The one list of languages this task keeps.
     *
     * Both removal commands are built from the tracks {@see processItem()} decides to
     * remove, so the detector and the command cannot disagree about a track.
     *
     * @return list<string>
     */
    private function languagesToKeep(): array
    {
        return $this->taskRunOptions->getStringList('languages_to_keep', self::DEFAULT_LANGUAGES_TO_KEEP);
    }

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly MediaInfoService  $mediainfoService,
        private readonly FileInstaller     $fileInstaller,
        private readonly TaskRunOptions    $taskRunOptions,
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
     * The videos with a stored subtitle track {@see processItem()} removes: outside the kept
     * languages, or untagged with Remove Undetermined Subtitles on, and not forced while Keep
     * Forced Subtitles is on.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $untagged = LiveFileQuery::untaggedLanguage('mt.language');
        $kept = $this->languageMatcher->sqlCondition('mt.language', 'mt.language_normalized', $this->languagesToKeep(), $allocator);
        $removed = $this->removeUntagged()
            ? SqlFragment::merge('', SqlFragment::raw("({$untagged} OR COALESCE("), $kept, SqlFragment::raw(', 0) = 0)'))
            : SqlFragment::merge('', SqlFragment::raw("NOT ({$untagged}) AND COALESCE("), $kept, SqlFragment::raw(', 0) = 0'));
        if ($this->keepForced()) {
            $removed = SqlFragment::merge('', SqlFragment::raw('mt.forced IS NOT 1 AND '), $removed);
        }
        $where = SqlFragment::merge(
            '',
            SqlFragment::raw('EXISTS (SELECT 1 FROM mediainfo_text_tracks mt WHERE mt.media_file_id = mf.id AND '),
            $removed,
            SqlFragment::raw(')'),
        );

        return $this->liveFileQuery->select($where, $allocator);
    }

    private function keepForced(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('keep_forced', self::DEFAULT_KEEP_FORCED), self::DEFAULT_KEEP_FORCED);
    }

    private function removeUntagged(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('remove_untagged', self::DEFAULT_REMOVE_UNTAGGED), self::DEFAULT_REMOVE_UNTAGGED);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }

        $languagesToKeep = $this->languagesToKeep();
        $non_english_subtitles = [];
        $removedTracks = [];
        $forcedKept = [];
        $untaggedKept = [];
        $becauses = [];
        $keptByPerson = [];

        $keepForced = $this->keepForced();
        $removeUntagged = $this->removeUntagged();

        foreach ($mediainfoResult->getValue()->textTracks as $track) {
            $trackLang = trim((string) $track->language);
            $untagged = in_array(strtolower($trackLang), ['', 'null', 'und'], true);
            if ($untagged && !$removeUntagged) {
                $untaggedKept[] = $track;
                continue;
            }
            if ($keepForced && $track->forced === true) {
                $forcedKept[] = $track;
                continue;
            }
            if ($untagged || !$this->languageMatcher->matches($trackLang, $languagesToKeep)) {
                // A track the person kept in Keep Tracks on an earlier output stays.
                if (ChosenTracks::kept($this->taskPlans, $taskRunFile->getRealPath(), $track)) {
                    $keptByPerson[] = $track;
                    continue;
                }
                $non_english_subtitles[] = $untagged ? 'Undetermined' : strtoupper($trackLang);
                $removedTracks[] = $track;
                $becauses[] = $untagged ? NameMark::fromStars('it has no language tag and *Remove Undetermined Subtitles* is on') : NameMark::fromStars('its language is not in *Subtitle Languages to Keep*');
            }
        }

        if ($mediainfoResult->getValue()->textTracks === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_SUBTITLES));
        }
        if (empty($non_english_subtitles) && $keptByPerson !== []) {
            return ItemResult::unchanged(TaskSkip::of(self::EVERY_REMOVAL_KEPT));
        }
        if (empty($non_english_subtitles)) {
            return ItemResult::unchanged($this->keptReport($languagesToKeep, $forcedKept, $untaggedKept));
        }

        $this->logger->verbose(['Removing... Non-English language found: ' . implode(' ', $non_english_subtitles)]);

        $container = strtolower($taskRunFile->getExtension());
        if (!VideoContainers::has(VideoContainers::REWRITE_TRACKS, $container)) {
            return $this->skippedItem(TaskSkip::of(self::UNSUPPORTED_CONTAINER), LogCategory::forClass(self::class));
        }

        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        // A new name the Long Name Handling mode refuses skips the file in the batch processor,
        // which finds the refusal in the cause.
        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not name the edited file')->withCause($planned);
        }

        // A dry run reports the tracks a real run would remove, so the monitor can show them
        // before anything is rewritten.
        if ($this->runOptions->isDryRun()) {
            // A MOV whose copy would lose a language is skipped with the reason, as the real run skips it.
            $orders = array_map(static fn(MediaInfoText $track): ?int => $track->streamOrder, $removedTracks);
            $checked = $this->removalWriter->checkInADryRun($taskRunFile, 'subtitle', $orders)->log($this->resultHandler, __METHOD__);
            if ($checked->isFailure()) {
                return Result::commandFailure('Could not remove the subtitle tracks', $checked->getLogLevel())->withCause($checked);
            }

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(TrackRemovalReport::build($this->languageUtils, $removedTracks, true, 'subtitle'))
                    ->build(),
                'Dry run: would remove subtitles.',
                LogLevel::Verbose,
            );
        }

        // The file is about to be remuxed, so it is claimed for the whole remux and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $orders = array_map(static fn(MediaInfoText $track): ?int => $track->streamOrder, $removedTracks);
        if (!TrackRemovalWriter::hasValidOrders($orders)) {
            return Result::invalidMetadataFailure(
                "Could not remove the subtitle tracks\nMediaInfo reports no stream order for a subtitle track to remove, so the file was left unchanged.",
            )->withCategory(LogCategory::forClass(self::class));
        }
        $removeResult = $this->removalWriter->remove($taskRunFile, 'subtitle', $orders)->log($this->resultHandler, __METHOD__);
        if ($removeResult->isFailure()) {
            return Result::commandFailure('Could not remove the subtitle tracks')->withCause($removeResult);
        }

        $this->logger->verbose('Non-English subtitles are removed.');

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report(ChosenTracks::reportOf($this->languageUtils, TrackRemovalReport::build($this->languageUtils, $removedTracks, false, 'subtitle'), $removedTracks, $becauses, $keptByPerson))
                ->build(),
        );
    }

    /**
     * @param list<string> $languages
     * @param list<MediaInfoText> $forced
     * @param list<MediaInfoText> $untagged
     */
    private function keptReport(array $languages, array $forced, array $untagged): TaskSkip
    {
        $names = SubtitleConversionReport::languageNames($this->languageUtils, $languages);
        $names = $names === '' ? 'the kept languages' : $names;
        $report = $forced === [] && $untagged === []
            ? TaskSkip::of(self::NOTHING_TO_REMOVE, languages: $names)
            : TaskSkip::of(self::NOTHING_TO_REMOVE_OR_KEPT, languages: $names);
        foreach ([['Forced; Keep Forced Subtitles is on', $forced], ['Untagged; Remove Undetermined Subtitles is off', $untagged]] as [$label, $tracks]) {
            if ($tracks !== []) {
                $items = array_map(static fn(MediaInfoText $track): array => [
                    'text' => 'Track ' . ($track->trackId ?? $track->streamOrder ?? 0) . ', ' . ($track->language ?? 'und'),
                    'title' => $track->title ?? '',
                ], $tracks);
                $report = $report->withDetail(FileReportDetail::tags($label, $items, FileReportTagTone::Kept));
            }
        }
        return $report;
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->removalWriter->cleanup();
    }
}

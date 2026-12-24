<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Embedding\BlankForcedSubtitleInserter;
use App\MediaProcessing\Subtitles\Embedding\BlankSubtitleFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\ScheduleOptionGuard;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Contracts\TriggerOptionGuard;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;

/** Adds a forced placeholder to videos with a default subtitle in the selected language. */
#[Task(
    key: 'e14e526a',
    label: 'Add Blank Forced Subtitle Tracks',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    description: 'An invisible forced subtitle becomes the first subtitle track in MKV, MP4, and M4V files with a default subtitle in the selected language. Existing tracks and their flags stay unchanged.',
    icon: 'fa-comment',
    category: 'subtitles',
    defaults: [
        'subtitle_format' => self::DEFAULT_SUBTITLE_FORMAT,
        'language' => self::DEFAULT_LANGUAGE,
        'track_title' => self::DEFAULT_TRACK_TITLE,
        'skip_existing_forced' => self::DEFAULT_SKIP_EXISTING_FORCED,
        'include_extensions' => BlankForcedSubtitleInserter::SUPPORTED_EXTENSIONS,
        'skip_processed' => false,
    ],
    optionsSchema: [
        ['key' => 'language', 'type' => 'text', 'label' => 'New Track Language',
            'description' => 'The language of the new track, such as en for English. Files need a default subtitle in this language.', 'heading' => 'New Track'],
        ['key' => 'subtitle_format', 'type' => 'select', 'label' => 'New Track Format',
            'options' => [['value' => 'auto', 'label' => 'Automatic'], ['value' => 'srt', 'label' => 'SRT'], ['value' => 'ass', 'label' => 'ASS'],
                ['value' => 'ssa', 'label' => 'SSA'], ['value' => 'vtt', 'label' => 'VTT']],
            'description' => 'Automatic matches the existing subtitles when they all share one supported format, and uses SRT otherwise. MP4 and M4V convert the new track to MOV_TEXT.', 'heading' => 'New Track'],
        ['key' => 'track_title', 'type' => 'text', 'label' => 'New Track Title',
            'description' => 'The new forced track shows this name. Blank leaves the track unnamed.', 'heading' => 'New Track'],
        ['key' => 'skip_existing_forced', 'type' => 'checkbox', 'label' => 'Skip Already Forced Files',
            'description' => 'Files with any forced subtitle track are skipped. When the option is off, such a file gains another blank forced track.',
            'heading' => 'Other', 'folded' => true],
    ],
    mutatesFiles: true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It adds one empty track, whose language, format, and title are chosen in ' . NameMark::OPEN . 'Run Again with Other Options' . NameMark::CLOSE . ', so the output holds nothing else a person could correct.',
    ]),
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        'An MP4 or M4V' => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
    ],
)]
class AddBlankForcedSubtitleTracks extends AbstractBatchProcessor implements ScheduleOptionGuard, TriggerOptionGuard
{
    #[\Override]
    public static function scheduleOptionRefusal(array $options): ?string
    {
        return Cast::toBool($options['skip_existing_forced'] ?? self::DEFAULT_SKIP_EXISTING_FORCED)
            ? null
            : NameMark::fromStars('*Add Blank Forced Subtitle Tracks* cannot run on a schedule with *Skip Already Forced Files* off, because each run adds another blank forced track to every file.');
    }

    /**
     * Sonarr and Radarr call a trigger again for the same video at an upgrade and a rename, and
     * Bazarr once for each subtitle it saves beside it, so with Skip Already Forced Files off
     * each call would add one more blank forced track, as each run of a schedule would.
     */
    #[\Override]
    public static function triggerOptionRefusal(array $options): ?string
    {
        return Cast::toBool($options['skip_existing_forced'] ?? self::DEFAULT_SKIP_EXISTING_FORCED)
            ? null
            : NameMark::fromStars('*Add Blank Forced Subtitle Tracks* cannot be started by a trigger with *Skip Already Forced Files* off, because another app calls a trigger again for the same video, and each call adds another blank forced track to it.');
    }

    public const string DEFAULT_SUBTITLE_FORMAT = 'auto';
    public const string DEFAULT_LANGUAGE = 'en';
    public const string DEFAULT_TRACK_TITLE = 'Forced';
    public const bool DEFAULT_SKIP_EXISTING_FORCED = true;

    #[SkipReason(when: 'The file is not an MKV, MP4, or M4V. A MOV is among them, because its remux cannot keep the forced flag.', blocked: true)]
    private const string UNSUPPORTED_CONTAINER = 'Supported video containers are MKV, MP4, and M4V. MOV remuxing cannot preserve the forced flag';

    #[SkipReason(when: 'An MP4 or M4V holds a data stream that is no timecode, such as the GPS track of an action camera, which the remux would drop.', blocked: true)]
    private const string DATA_STREAM = 'The video has a data stream that cannot be preserved by this remux';

    #[SkipReason(when: '*Skip Already Forced Files* is on and a subtitle track of the video is flagged forced, in any language.')]
    private const string FORCED_EXISTS = 'The video already has a forced subtitle track';

    #[SkipReason(when: 'No subtitle track of the video is flagged default, is not forced, and is in the *New Track Language*.')]
    private const string NO_DEFAULT_SUBTITLE = 'The video has no default subtitle in {language}';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TaskRunOptions $taskOptions,
        private readonly ContainerLayoutReader $layouts,
        private readonly BlankForcedSubtitleInserter $inserter,
        private readonly FileInstaller $installer,
        private readonly LanguageUtils $languages,
        private readonly LanguageMatcher $languageMatcher,
        private readonly LiveFileQuery $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The live files with a default, unforced subtitle track in the Language.
     *
     * With Skip Already Forced Files on, a file with a forced subtitle track in any
     * language is left out too. A NULL flag counts as either value, so a track whose flags
     * MediaInfo left blank keeps its file for the check in processItem().
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $languageKey = $this->languageKey();
        $condition = SqlFragment::merge(
            '',
            SqlFragment::raw(<<<SQL
            EXISTS (
                SELECT 1 FROM mediainfo_text_tracks mt
                WHERE mt.media_file_id = mf.id
                  AND (mt."default" = 1 OR mt."default" IS NULL)
                  AND (mt.forced = 0 OR mt.forced IS NULL)
                  AND
            SQL),
            $this->languageMatcher->sqlCondition('mt.language', 'mt.language_normalized', $languageKey === null ? [] : [$languageKey], $allocator),
            SqlFragment::raw(')'),
        );
        if ($this->skipsExistingForced()) {
            $condition = SqlFragment::merge('', $condition, SqlFragment::raw(<<<SQL

              AND NOT EXISTS (
                SELECT 1 FROM mediainfo_text_tracks ft
                WHERE ft.media_file_id = mf.id AND ft.forced = 1
              )
            SQL));
        }

        return $this->liveFileQuery->select($condition, $allocator);
    }

    /**
     * Refuses a New Track Language or New Track Format the task cannot use before any file is searched.
     *
     * @return Result<null>
     */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        return $this->optionRefusal() ?? Result::success('Language and subtitle format accepted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $container = ContainerFormat::fromExtension($taskRunFile->getExtension());
        if (!in_array(strtolower($taskRunFile->getExtension()), BlankForcedSubtitleInserter::SUPPORTED_EXTENSIONS, true) || $container === null) {
            return ItemResult::skippedReason(TaskSkip::of(self::UNSUPPORTED_CONTAINER))->withCategory(LogCategory::forClass(self::class));
        }
        $refusal = $this->optionRefusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $format = BlankSubtitleFormat::tryFrom($this->formatOption());
        $languageKey = (string) $this->languageKey();
        $language = (string) $this->languages->iso639Code($languageKey);
        $read = $this->layouts->read($taskRunFile->getRealPath(), $container, ffmpegWrites: true)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the tracks')->withCause($read);
        }
        $layout = $read->getValue();
        $skip = $this->skipReason($layout, $languageKey);
        if ($skip !== null) {
            return ItemResult::skippedReason($skip)->withCategory(LogCategory::forClass(self::class));
        }
        // A new name the Long Name Handling mode refuses skips the file in the batch processor,
        // which finds the refusal in the cause.
        $planned = $this->installer->planNewVersionPath($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not name the edited file')->withCause($planned);
        }

        $format ??= BlankSubtitleFormat::automaticFor($layout);
        $title = trim(Cast::toString($this->taskOptions->get('track_title', self::DEFAULT_TRACK_TITLE)));
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report(FileReport::summary('Would add a blank forced ' . strtoupper($format->value) . ' subtitle track in ' . $this->languages->displayName($language)))
                ->build());
        }
        // The file is about to change, so it is claimed only now. The layout above was read
        // unclaimed, and the claim's staleness check covers a file that moved since.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $mux = $this->inserter->insert($taskRunFile, $layout, $format, $title, $language)->log($this->resultHandler, __METHOD__);
        if ($mux->isFailure()) {
            return Result::commandFailure('Could not add the track')->withCause($mux);
        }
        $install = $this->installer->installNewVersion($taskRunFile, $mux->getValue())->log($this->resultHandler, __METHOD__);
        if ($install->isFailure()) {
            return Result::fileSystemFailure('Could not install the edited file')->withCause($install);
        }

        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()
            ->report(FileReport::summary('Added a blank forced ' . strtoupper($format->value) . ' subtitle track in ' . $this->languages->displayName($language)))
            ->build());
    }

    /**
     * The failure a New Track Language or New Track Format the task cannot use gives, or null when both
     * can be used.
     *
     * @return Result<never>|null
     */
    private function optionRefusal(): ?Result
    {
        $formatOption = $this->formatOption();
        if ($formatOption !== '' && $formatOption !== 'auto' && BlankSubtitleFormat::tryFrom($formatOption) === null) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*New Track Format* must be *Automatic*, SRT, ASS, SSA, or VTT.'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->languages->iso639Code($this->languageKey()) === null) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*New Track Language* must be a recognized language code or name, such as en for English.'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return null;
    }

    private function formatOption(): string
    {
        return strtolower(trim(Cast::toString($this->taskOptions->get('subtitle_format', self::DEFAULT_SUBTITLE_FORMAT))));
    }

    /**
     * The New Track Language as the ISO 639-1 key the per-file check and the query both compare.
     *
     * A regional tag such as en-US reads as its language, as the check reads every track.
     */
    private function languageKey(): ?string
    {
        return $this->languages->normalizeToIso2(Cast::toString($this->taskOptions->get('language', self::DEFAULT_LANGUAGE)));
    }

    private function skipsExistingForced(): bool
    {
        return Cast::toBool($this->taskOptions->get('skip_existing_forced', self::DEFAULT_SKIP_EXISTING_FORCED));
    }

    /** The task requires an ordinary default subtitle in the selected language. */
    private function skipReason(ContainerLayout $layout, string $languageKey): ?TaskSkip
    {
        $skipForced = $this->skipsExistingForced();
        $hasDefaultSubtitle = false;
        foreach ($layout->tracks as $track) {
            if ($layout->format === ContainerFormat::Mp4 && $track->kind === TrackKind::Data) {
                return TaskSkip::of(self::DATA_STREAM);
            }
            if (!$track->isSubtitle()) {
                continue;
            }
            if ($skipForced && $track->properties->forced) {
                return TaskSkip::of(self::FORCED_EXISTS);
            }
            if ($track->properties->default && !$track->properties->forced
                && $this->languages->normalizeToIso2((string) $track->properties->language) === $languageKey) {
                $hasDefaultSubtitle = true;
            }
        }

        return $hasDefaultSubtitle ? null : TaskSkip::of(self::NO_DEFAULT_SUBTITLE, language: $this->languages->displayName($languageKey));
    }
}

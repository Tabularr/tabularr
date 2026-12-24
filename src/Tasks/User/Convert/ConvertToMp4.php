<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\DurationToleranceValidator;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReportDetail;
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

#[Task(
    key                       : 'e40c0c9c',
    label                     : 'Convert to MP4',
    writesFiles               : true,
    schedulable               : Schedulable::Yes,
    triggerable               : Triggerable::Yes,
    stagesOutput              : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It copies the tracks into MP4 as they are, so the output holds no choice a person could correct, and a subtitle MP4 cannot hold is said under ' . NameMark::OPEN . 'Wait When Unsure' . NameMark::CLOSE . '.',
    ]),
    description               : 'Videos in other containers are converted to MP4 without re-encoding their video or audio.',
    changeVerb                : 'converted',
    icon                      : 'fa-mobile-screen',
    category                  : 'convert',
    defaults                  : [
        'include_extensions'                   => ['@video'],
        'exclude_extensions'                   => ['mp4'],
        'skip_processed'                 => false,
        'duration_tolerance_ratio'       => self::DEFAULT_DURATION_TOLERANCE_RATIO,
        'duration_tolerance_min_seconds' => self::DEFAULT_DURATION_TOLERANCE_MIN_SECONDS,
        'incompatible_subtitles'         => self::DEFAULT_INCOMPATIBLE_SUBTITLES,
    ],
    optionsSchema             : [
        [
            'key'         => 'duration_tolerance_ratio',
            'type'        => 'number',
            'label'       => 'Output Duration Tolerance',
            'description' => 'The converted file is rejected when its duration differs from the original by more than this fraction of the original runtime. 0.01 is 1%.',
            'min'         => 0,
            'max'         => 1,
            'step'        => 0.001,
            'unit'        => 'of the runtime',
        ],
        [
            'key'         => 'duration_tolerance_min_seconds',
            'type'        => 'number',
            'label'       => 'Minimum Output Duration Tolerance',
            'description' => 'The output duration tolerance never falls below this, however short the file. Without it, a 10-second clip gets only 0.1 s of slack at the default ratio, and rounding alone fails it.',
            'min'         => 0,
            'step'        => 0.5,
            'unit'        => 'seconds',
        ],
        [
            'key'         => 'incompatible_subtitles',
            'type'        => 'select',
            'label'       => 'Incompatible Subtitle Handling',
            'description' => 'A file with an image subtitle, such as PGS or VobSub, which MP4 cannot hold, is skipped or converted without it. Skip File leaves it unconverted, and Drop Tracks converts it without those tracks. Styled subtitles become plain MP4 text.',
            'options'     => [
                ['value' => self::SUBTITLES_SKIP_FILE, 'label' => 'Skip File'],
                ['value' => self::SUBTITLES_DROP, 'label' => 'Drop Tracks'],
            ],
        ],
    ],
    allowDuplicateWhileRunning: true,
    parallelLimit             : 3,
    neverGoesAhead            : true,
    mutatesFiles              : true,
    leavesDiscTreesWhole      : true,
    // The conversion is FfmpegProcessor, on every file and with no fallback, and MediaInfo
    // reads each output's duration before it replaces the source.
    requiredTools             : [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
    notice: [
        'message' => 'Video and audio are copied without re-encoding. Compatible subtitle tracks are converted to MP4 text subtitles.',
        'type' => 'info',
    ],
    toolsFor: [
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    removesTracks: true,
    takesFilesOut: true,
    removesFilesTitle: 'Puts an MP4 file in place of the original video, which goes to the trash.',
)]
class ConvertToMp4 extends AbstractBatchProcessor implements ScheduleOptionGuard, TriggerOptionGuard
{
    private const string TARGET_EXTENSION = 'mp4';

    #[SkipReason(when: '*Incompatible Subtitle Handling* is *Skip File*, and the file has an image subtitle or another kind MP4 cannot hold, as the MediaInfo the library holds reads it.')]
    private const string INCOMPATIBLE_SUBTITLES = 'MP4 cannot hold {subtitles}. Set *Incompatible Subtitle Handling* to *Drop Tracks* to convert it without them';

    #[SkipReason(when: 'The file is already an MP4, and *Required Extensions* does not list mp4 by name.')]
    private const string ALREADY_TARGET = 'Already an MP4, and *Required Extensions* does not list mp4';

    /** 1% of the original runtime. */
    public const float DEFAULT_DURATION_TOLERANCE_RATIO = 0.01;

    /** The floor the ratio is measured against. See the option's description. */
    public const float DEFAULT_DURATION_TOLERANCE_MIN_SECONDS = 1.0;

    public const string SUBTITLES_SKIP_FILE = 'skip';
    public const string SUBTITLES_DROP = 'drop';

    /** A subtitle track is never lost unless the run asks for it. */
    public const string DEFAULT_INCOMPATIBLE_SUBTITLES = self::SUBTITLES_SKIP_FILE;

    public function __construct(
        Config                     $config,
        LoggerInterface            $logger,
        ResultHandler              $resultHandler,
        private readonly FfmpegProcessor            $ffmpegProcessor,
        private readonly MediaInfoService           $mediainfoService,
        private readonly LiveFileQuery              $liveFileQuery,
        private readonly DurationToleranceValidator $durationToleranceValidator,
        private readonly TaskRunOptions             $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * After `@video` expands onto Config, drop the target extension unless the user listed
     * it as a literal token. The query SQL and FileFilter then consume the same list.
     *
     * @return Result<null>
     */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        if ($this->rawIncludeExtensionsContainTargetLiteral()) {
            return Result::success('prepareDiscovery: target extension kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $filtered = [];
        foreach ($this->runOptions->getIncludeExtensions() as $ext) {
            $normalized = strtolower(trim((string) $ext));
            if ($normalized !== '' && $normalized !== self::TARGET_EXTENSION) {
                $filtered[] = $normalized;
            }
        }
        $this->runOptions->replaceIncludeExtensions($filtered);

        return Result::success('prepareDiscovery: dropped ' . self::TARGET_EXTENSION . ' from include_extensions.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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

        // The source extensions are a run option, so they are bound.
        $fragments = [SqlFragment::inList(
            'LOWER(mf.file_extension)',
            $this->normalizeExtensions($this->resolveSourceExtensions()),
            $allocator,
        )];

        // Exclude files that are already MP4, unless the user listed 'mp4' in include_extensions.
        // That makes a remux of an existing MP4 a deliberate request, to rebuild the
        // container, rather than a redundant no-op.
        if (!$this->targetExtensionExplicitlyIncluded()) {
            $targetExt = $allocator->next();
            $fragments[] = new SqlFragment(
                ' AND LOWER(mf.file_extension) != ' . $targetExt,
                [$targetExt => [self::TARGET_EXTENSION, SQLITE3_TEXT]],
            );
        }

        return $this->liveFileQuery->select(SqlFragment::merge('', ...$fragments), $allocator);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $originalPath = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($originalPath), LogCategory::forClass(self::class));

        // Do not remux an MP4 back into an MP4. The `!= 'mp4'` guard in getSearchQuery()
        // fires in query search mode alone. Every other discovery path, meaning explicit
        // target_paths, run_all and database mode, reaches here through FileSearch and
        // FileFilter, whose only extension gate is include_extensions, and an empty include_extensions
        // accepts every extension including MP4. This is the one place every path
        // converges, so the invariant is enforced here.
        //
        // include_extensions is the escape hatch. Listing 'mp4' there makes the remux a
        // deliberate request, to rebuild the container, and it is honored.
        if (strtolower(FileExtension::of($originalPath)) === self::TARGET_EXTENSION
            && !$this->targetExtensionExplicitlyIncluded()) {
            return ItemResult::skippedReason(TaskSkip::of(self::ALREADY_TARGET))->withCategory(LogCategory::forClass(self::class));
        }

        $originalDurationResult = $this->getDurationFromLibraryMediaInfo($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($originalDurationResult->isFailure()) {
            return $originalDurationResult;
        }
        $originalDuration = $originalDurationResult->getValue();

        // Skip File is decided here, before the remux, so the file is skipped rather than
        // failed by the remux plan's refusal, and a dry run says so too.
        if ($this->incompatibleSubtitlesOption() === self::SUBTITLES_SKIP_FILE) {
            $incompatible = $this->incompatibleSubtitles($taskRunFile);
            if ($incompatible !== []) {
                return $this->skippedItem(
                    TaskSkip::of(self::INCOMPATIBLE_SUBTITLES, subtitles: implode(', ', $incompatible)),
                    LogCategory::forClass(self::class),
                );
            }
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()
                    ->report(ConversionReport::wouldConvert($originalPath, 'mp4'))
                    ->build(),
            );
        }

        // The conversion runs from here, so the source is claimed for the whole convert and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $this->ffmpegProcessor->setIsDryRun($this->runOptions->isDryRun());
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setForcedOutputContainer(self::TARGET_EXTENSION);
        $this->ffmpegProcessor->setDropIncompatibleSubtitles($this->incompatibleSubtitlesOption() === self::SUBTITLES_DROP);
        $this->ffmpegProcessor->setFinalize(false);

        $remuxResult = $this->ffmpegProcessor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($remuxResult->isFailure()) {
            return Result::commandFailure('Could not remux the file')->withCause($remuxResult);
        }

        $outputDurationResult = $this->getDurationFromTempFileInMemory($this->ffmpegProcessor->getTempFile())
            ->log($this->resultHandler, __METHOD__);
        if ($outputDurationResult->isFailure()) {
            return $outputDurationResult;
        }
        $outputDuration = $outputDurationResult->getValue();

        $isWithinToleranceResult = $this->isDurationWithinTolerance(Cast::toFloat($originalDuration), Cast::toFloat($outputDuration))
            ->log($this->resultHandler, __METHOD__);
        if ($isWithinToleranceResult->isFailure()) {
            return $isWithinToleranceResult;
        }

        // Measured before the install replaces the source.
        $tempFile = $this->ffmpegProcessor->getTempFile();
        $report = ConversionReport::of($originalPath, $tempFile, ConversionReport::sizeOf($originalPath), ConversionReport::sizeOf($tempFile));
        // A subtitle the MP4 leaves out or keeps as plain text is what Wait When Unsure holds for
        // a look, because the conversion loses it.
        $lost = $this->subtitlesLost($taskRunFile);
        if ($lost instanceof Result) {
            return Result::invalidMetadataFailure('Could not read which subtitles the MP4 loses')->withCause($lost);
        }
        $reviewReason = $this->holdWhenUnsure($taskRunFile, $lost, 'the converted file waits');

        $finalizeResult = $this->ffmpegProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::fileSystemFailure('Could not install the converted file')->withCause($finalizeResult);
        }

        // The install choke point recorded the replacement on the item, and the reconciler
        // derives the lineage from it. The task declares no path.
        $outcome = (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markNeedsUpdate()
            ->report($reviewReason === null ? $report : $report->withDetail(FileReportDetail::text($reviewReason)))
            ->build();

        return Result::successWithObject($reviewReason === null ? $outcome : $outcome->needingALook($reviewReason));
    }

    /**
     * What the conversion loses of the file's subtitles, as a clause, or null when it loses
     * nothing: the tracks Drop Tracks leaves out because an MP4 cannot hold them, and the styled
     * tracks an MP4 keeps as plain text. A read a time limit ended leaves that unknown, so its
     * failure is the answer.
     *
     * @return string|Result<never>|null
     */
    private function subtitlesLost(TaskRunFile $taskRunFile): string|Result|null
    {
        $read = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return WorkStops::in($read) === null ? null : $read;
        }
        $clauses = [];
        $dropped = $this->incompatibleSubtitlesOption() === self::SUBTITLES_DROP ? SubtitleContainerAnalyzer::mp4IncompatibleSubtitles($read->getValue()) : [];
        if ($dropped !== []) {
            $clauses[] = 'the MP4 leaves out ' . ListWords::joined($dropped) . ', which it cannot hold';
        }
        $flattened = SubtitleContainerAnalyzer::mp4FlattenedSubtitles($read->getValue());
        if ($flattened !== []) {
            $clauses[] = 'the MP4 keeps the words of ' . ListWords::joined($flattened) . ' but not the styling';
        }

        return $clauses === [] ? null : implode(', and ', $clauses);
    }

    private function incompatibleSubtitlesOption(): string
    {
        return Cast::toString(
            $this->taskRunOptions->get('incompatible_subtitles', self::DEFAULT_INCOMPATIBLE_SUBTITLES),
            self::DEFAULT_INCOMPATIBLE_SUBTITLES,
        );
    }

    /**
     * The subtitle tracks MP4 cannot hold, from the MediaInfo the duration check read.
     *
     * @return list<string>
     */
    private function incompatibleSubtitles(TaskRunFile $taskRunFile): array
    {
        $read = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        return $read->isFailure() ? [] : SubtitleContainerAnalyzer::mp4IncompatibleSubtitles($read->getValue());
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->ffmpegProcessor->setForcedOutputContainer(null);
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setDropIncompatibleSubtitles(false);
        $this->ffmpegProcessor->cleanup();
    }

    /**
     * Whether the user explicitly opted the target extension into include_extensions.
     *
     * An empty include_extensions, meaning every extension, is deliberately not an opt-in. This
     * task converts other containers to MP4, so a bare instruction to process everything
     * must not sweep existing MP4s into a redundant remux. Only 'mp4' spelled out in the
     * list counts.
     */
    private function targetExtensionExplicitlyIncluded(): bool
    {
        foreach ($this->runOptions->getIncludeExtensions() as $ext) {
            if (strtolower(trim((string) $ext)) === self::TARGET_EXTENSION) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the unexpanded run options list the target as a bare token. `@video`
     * expanding to include mp4 is not an opt-in to remux existing MP4s.
     */
    private function rawIncludeExtensionsContainTargetLiteral(): bool
    {
        return self::listsTargetByName($this->taskRunOptions->get('include_extensions', []));
    }

    /** Whether an unexpanded Required Extensions value names the target extension itself. */
    private static function listsTargetByName(mixed $raw): bool
    {
        if (!is_array($raw)) {
            return false;
        }

        foreach ($raw as $item) {
            $token = strtolower(ltrim(trim(Cast::toString($item)), '.'));
            if ($token === self::TARGET_EXTENSION) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    public static function scheduleOptionRefusal(array $options): ?string
    {
        return self::listsTargetByName($options['include_extensions'] ?? [])
            ? NameMark::fromStars('*Convert to MP4* cannot run on a schedule with mp4 in *Required Extensions*, because each run converts every MP4 file to MP4 again.')
            : null;
    }

    /**
     * Sonarr and Radarr call a trigger at an import, an upgrade, and a rename of one video, and each
     * call converts a MP4 file to MP4 again, which writes the same tracks into a new file and puts
     * the file it replaces in the trash, so a trigger refuses mp4 in Required Extensions as a
     * schedule does.
     */
    #[\Override]
    public static function triggerOptionRefusal(array $options): ?string
    {
        return self::listsTargetByName($options['include_extensions'] ?? [])
            ? 'Convert to MP4 cannot be started by a trigger with mp4 in Required Extensions, because another app calls a trigger again for the same video, and each call converts the MP4 file to MP4 again and puts the file it replaces in the trash.'
            : null;
    }

    /**
     * @return array<int, string>
     */
    private function resolveSourceExtensions(): array
    {
        $includeExtensions = array_values(array_filter(array_map(
            static fn(mixed $ext): string => strtolower(trim((string) $ext)),
            $this->runOptions->getIncludeExtensions(),
        ), static fn(string $ext): bool => $ext !== ''));

        return array_values(array_unique($includeExtensions));
    }

    /**
     * @param array<int, string> $extensions
     */
    /**
     * Lowercase the extensions. There is no quoting, because they are bound.
     *
     * The empty case collapses to the target extension, which the next condition excludes,
     * so it matches nothing.
     *
     * @param array<int, string> $extensions
     * @return list<string>
     */
    private function normalizeExtensions(array $extensions): array
    {
        if ($extensions === []) {
            return [self::TARGET_EXTENSION];
        }

        return array_values(array_map(static fn(string $ext): string => strtolower($ext), $extensions));
    }

    /** @return Result<mixed> */

    private function getDurationFromLibraryMediaInfo(TaskRunFile $taskRunFile): Result
    {
        $getMediaInfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($getMediaInfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the original duration')->withCause($getMediaInfoResult);
        }

        /** @var MediaInfoRecord $mediainfo */
        $mediainfo = $getMediaInfoResult->getValue();
        $general = $mediainfo->general;
        $duration = $general?->duration;
        if ($duration === null || $duration <= 0) {
            return Result::invalidMetadataFailure('Could not read the original duration');
        }

        return Result::successWithFloat((float) $duration);
    }

    /** @return Result<mixed> */

    private function getDurationFromTempFileInMemory(string $tempFile): Result
    {
        $getMediaInfoResult = $this->mediainfoService->getMediaInfoForPathInMemory($tempFile)
            ->log($this->resultHandler, __METHOD__);
        if ($getMediaInfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the output duration')->withCause($getMediaInfoResult);
        }

        /** @var MediaInfoRecord $mediainfo */
        $mediainfo = $getMediaInfoResult->getValue();
        $general = $mediainfo->general;
        $duration = $general?->duration;
        if ($duration === null || $duration <= 0) {
            return Result::invalidMetadataFailure('Could not read the output duration');
        }

        return Result::successWithFloat((float) $duration);
    }

    /** @return Result<mixed> */

    private function isDurationWithinTolerance(float $originalDuration, float $outputDuration): Result
    {
        // The tolerance is passed explicitly, so the policy lives with the task rather than
        // in the parameter defaults of the validator every task shares.
        $validation = $this->durationToleranceValidator->validate(
            $originalDuration,
            $outputDuration,
            Cast::toFloat(
                $this->taskRunOptions->get('duration_tolerance_ratio', self::DEFAULT_DURATION_TOLERANCE_RATIO),
                self::DEFAULT_DURATION_TOLERANCE_RATIO,
            ),
            Cast::toFloat(
                $this->taskRunOptions->get('duration_tolerance_min_seconds', self::DEFAULT_DURATION_TOLERANCE_MIN_SECONDS),
                self::DEFAULT_DURATION_TOLERANCE_MIN_SECONDS,
            ),
        );
        if ($validation->isFailure()) {
            return Result::unexpectedValueFailure(
                "The converted file's duration differs from the original\n"
                . sprintf('Original: %.3f s, output: %.3f s', $originalDuration, $outputDuration),
            )->withCause($validation);
        }
        return $validation;
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\DurationToleranceValidator;
use App\MediaProcessing\Conversion\TracksLeftOut;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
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
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Contracts\TriggerOptionGuard;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;

/** @return Result<null> */
#[Task(
    key                       : '4c0462e8',
    label                     : 'Convert to MKV',
    writesFiles               : true,
    schedulable               : Schedulable::Yes,
    triggerable               : Triggerable::Yes,
    stagesOutput              : true,
    description               : 'Videos in other containers are converted to MKV without re-encoding their video or audio.',
    changeVerb                : 'converted',
    icon                      : 'fa-file-video',
    category                  : 'convert',
    defaults                  : [
        'include_extensions'                   => ['@video'],
        'exclude_extensions'                   => ['mkv'],
        'skip_processed'                 => false,
        'duration_tolerance_ratio'       => self::DEFAULT_DURATION_TOLERANCE_RATIO,
        'duration_tolerance_min_seconds' => self::DEFAULT_DURATION_TOLERANCE_MIN_SECONDS,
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
    ],
    allowDuplicateWhileRunning: true,
    parallelLimit             : 3,
    mutatesFiles              : true,
    leavesDiscTreesWhole      : true,
    // Every file goes through MkvMergeProcessor. No branch produces an MKV without it, so
    // a machine without mkvmerge cannot run this task at all. ffprobe and MediaInfo read what
    // mkvmerge does not.
    requiredTools             : [\App\Core\Process\ExternalTool::MkvMerge, \App\Core\Process\ExternalTool::Ffprobe, \App\Core\Process\ExternalTool::MediaInfo],
    notice: [
        'message' => 'Video and audio are copied without re-encoding, and MP4 text subtitles become SRT. Titles, languages, and flags stay as far as the container holds them. A conversion that left out an audio or subtitle track always waits in Staged Files for review, even when Auto-accept is enabled.',
        'type' => 'info',
    ],
)]
class ConvertToMkv extends AbstractBatchProcessor implements ScheduleOptionGuard, TriggerOptionGuard
{
    private const string TARGET_EXTENSION = 'mkv';

    #[SkipReason(when: 'The file is already an MKV, and Required Extensions does not list mkv by name.')]
    private const string ALREADY_TARGET = 'Already an MKV, and Required Extensions does not list mkv';

    /** 1% of the original runtime. */
    public const float DEFAULT_DURATION_TOLERANCE_RATIO = 0.01;

    /** The floor the ratio is measured against. See the option's description. */
    public const float DEFAULT_DURATION_TOLERANCE_MIN_SECONDS = 1.0;

    public function __construct(
        Config                     $config,
        LoggerInterface            $logger,
        ResultHandler              $resultHandler,
        private readonly MkvMergeProcessor          $mkvMergeProcessor,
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

        // Exclude files that are already MKV, unless the user listed 'mkv' in include_extensions.
        // That makes a remux of an existing MKV a deliberate request, to rebuild the
        // container or strip tags, rather than a redundant no-op.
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

        // Do not remux an MKV back into an MKV. The `!= 'mkv'` guard in getSearchQuery()
        // fires in query search mode alone. Every other discovery path, meaning explicit
        // target_paths, run_all and database mode, reaches here through FileSearch and
        // FileFilter, whose only extension gate is include_extensions, and an empty include_extensions
        // accepts every extension including MKV. This is the one place every path
        // converges, so the invariant is enforced here.
        //
        // include_extensions is the escape hatch. Listing 'mkv' there makes the remux a
        // deliberate request, to rebuild the container or strip tags, and it is honored.
        if (strtolower(pathinfo($originalPath, PATHINFO_EXTENSION)) === self::TARGET_EXTENSION
            && !$this->targetExtensionExplicitlyIncluded()) {
            return ItemResult::skippedReason(TaskSkip::of(self::ALREADY_TARGET))->withCategory(LogCategory::forClass(self::class));
        }

        $originalResult = $this->readOriginal($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($originalResult->isFailure()) {
            return $originalResult;
        }
        $original = $originalResult->getValue();

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()
                    ->report(ConversionReport::wouldConvert($originalPath, 'mkv'))
                    ->build(),
            );
        }

        // The conversion runs from here, so the source is claimed for the whole convert and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $this->mkvMergeProcessor->setIsDryRun($this->runOptions->isDryRun());
        $this->mkvMergeProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->mkvMergeProcessor->setFinalize(false);

        $remuxResult = $this->mkvMergeProcessor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($remuxResult->isFailure()) {
            return Result::commandFailure('Could not remux the file')->withCause($remuxResult);
        }

        $tempFile = $this->mkvMergeProcessor->getTempFile();
        $outputResult = $this->readOutput($tempFile)->log($this->resultHandler, __METHOD__);
        if ($outputResult->isFailure()) {
            return $outputResult;
        }
        $output = $outputResult->getValue();

        $isWithinToleranceResult = $this->isDurationWithinTolerance($original->general->duration ?? 0.0, $output->general->duration ?? 0.0)
            ->log($this->resultHandler, __METHOD__);
        if ($isWithinToleranceResult->isFailure()) {
            return $isWithinToleranceResult;
        }

        // Measured before the install replaces the source.
        $report = ConversionReport::of($originalPath, $tempFile, ConversionReport::sizeOf($originalPath), ConversionReport::sizeOf($tempFile));

        // mkvmerge leaves out a track it cannot read without saying so, and the source goes to
        // the trash, so such a file is never installed without a look.
        $leftOut = TracksLeftOut::between($original, $output);
        if ($leftOut !== '') {
            $report = $report->withDetail(FileReportDetail::text($leftOut));
            $taskRunFile->setHoldsOutput(true);
        }

        $finalizeResult = $this->mkvMergeProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::fileSystemFailure('Could not install the converted file')->withCause($finalizeResult);
        }

        // The install choke point recorded the replacement on the item, and the reconciler
        // derives the lineage from it. The task declares no path.
        $outcome = (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markNeedsUpdate()
            ->report($report)
            ->build();

        return Result::successWithObject($leftOut === '' ? $outcome : $outcome->needingALook($leftOut));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->mkvMergeProcessor->cleanup();
    }

    /**
     * Whether the user explicitly opted the target extension into include_extensions.
     *
     * An empty include_extensions, meaning every extension, is deliberately not an opt-in. This
     * task converts other containers to MKV, so a bare instruction to process everything
     * must not sweep existing MKVs into a redundant remux. Only 'mkv' spelled out in the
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
     * expanding to include mkv is not an opt-in to remux existing MKVs.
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
            ? 'Convert to MKV cannot run on a schedule with mkv in Required Extensions, because each run converts every MKV file to MKV again.'
            : null;
    }

    /**
     * Sonarr and Radarr call a trigger at an import, an upgrade, and a rename of one video, and each
     * call converts a MKV file to MKV again, which writes the same tracks into a new file and puts
     * the file it replaces in the trash, so a trigger refuses mkv in Required Extensions as a
     * schedule does.
     */
    #[\Override]
    public static function triggerOptionRefusal(array $options): ?string
    {
        return self::listsTargetByName($options['include_extensions'] ?? [])
            ? 'Convert to MKV cannot be started by a trigger with mkv in Required Extensions, because another app calls a trigger again for the same video, and each call converts the MKV file to MKV again and puts the file it replaces in the trash.'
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

    /**
     * The original's MediaInfo, which must state a duration.
     *
     * @return Result<MediaInfoRecord>
     */
    private function readOriginal(TaskRunFile $taskRunFile): Result
    {
        $read = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the original duration')->withCause($read);
        }

        return self::statesDuration($read->getValue()) ? $read : Result::invalidMetadataFailure('Could not read the original duration');
    }

    /**
     * The output's MediaInfo, which must state a duration.
     *
     * @return Result<MediaInfoRecord>
     */
    private function readOutput(string $tempFile): Result
    {
        $read = $this->mediainfoService->getMediaInfoForPathInMemory($tempFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the output duration')->withCause($read);
        }

        return self::statesDuration($read->getValue()) ? $read : Result::invalidMetadataFailure('Could not read the output duration');
    }

    private static function statesDuration(MediaInfoRecord $record): bool
    {
        return ($record->general->duration ?? 0.0) > 0;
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

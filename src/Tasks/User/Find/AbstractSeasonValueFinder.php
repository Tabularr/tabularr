<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\ComparesSeasonFilesInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseNames;
use App\Tasks\Logging\BatchLogPresenter;

/** Compares each file's value with the other values in its season. */
abstract class AbstractSeasonValueFinder extends AbstractBatchProcessor implements ComparesSeasonFilesInterface
{
    public const bool DEFAULT_IGNORE_UNKNOWN = false;

    protected bool $groupIsFlagged = false;

    protected ?SeasonValueComparison $comparison = null;

    /** @var list<string> */
    protected array $valueLabels = [];

    /** @var array<array-key, string> */
    private array $labelsByValue = [];

    private int $flaggedGroupId = 0;

    /** @var array<int, string> */
    private array $fileValues = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        protected readonly DisplayUtils $displayUtils,
        private readonly BatchLogPresenter $presenter,
        protected readonly TaskRunOptions $taskRunOptions,
        protected readonly ?EpisodeLabelResolver $episodeLabelResolver = null,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * @param array<int, array{int, int}> $episodeLabels The season and the episode number of each entry of the files.
     * @param list<string> $streamingPlatforms
     * @return Result<string>
     */
    abstract protected function readFileValue(TaskRunFile $file, array $episodeLabels, array $streamingPlatforms): Result;

    /** The unknown sentinel, or null when every value participates. */
    abstract protected function unknownValue(): ?string;

    /** The result column that holds the season's distinct values. */
    abstract protected function groupColumn(): string;

    /** The text logged for a matched file. */
    abstract protected function matchedMessage(): string;

    /** @return array<string, int|string> */
    abstract protected function fileResultValues(TaskRunFile $file): array;

    /** The file's info line, or null when its uniform season has no per-file log. */
    abstract protected function fileLogLine(TaskRunFile $file): ?string;

    /** The reason a file of a season with at most one included value is left as it was. */
    abstract protected function uniformReason(TaskRunFile $file): TaskSkip;

    /** The reason a file of a mixed season is left as it was, or skipped under Ignore Unknown. */
    abstract protected function unmatchedReason(TaskRunFile $file): TaskSkip;

    /** Reports a file whose value differs from its season's. */
    abstract protected function matchReport(TaskRunFile $file): FileReport;

    /** What the task compares, in the plural, as "release groups" in "3 release groups". */
    abstract protected function valueNouns(): string;

    /** The display label for one comparison value. */
    protected function valueLabel(string $value, TaskRunFile $file): string
    {
        return $value === $this->unknownValue() ? 'Unknown' : $value;
    }

    /** The group column's representation of one comparison value. */
    protected function groupValueLabel(string $value): string
    {
        return $this->labelsByValue[$value];
    }

    /** What separates two values in the group column, which a value's own label must not hold. */
    protected function groupValueSeparator(): string
    {
        return ', ';
    }

    /**
     * The season's distinct values in the order its files first showed them, as the task stores
     * them, for a task whose report shows each value as data rather than as its label.
     *
     * @return list<string>
     */
    protected function seasonValues(): array
    {
        return array_map(strval(...), array_keys($this->labelsByValue));
    }

    /** The season's unique majority as the task stores it, or null for a tie. */
    protected function majorityValue(): ?string
    {
        return $this->comparison?->majority;
    }

    /** The display label of the season's unique majority, or null for a tie. */
    protected function majorityLabel(): ?string
    {
        $majority = $this->comparison?->majority;
        return $majority === null ? null : $this->labelsByValue[$majority];
    }

    /** Whether direct item processing records columns for a uniform season. */
    protected function recordsUniformFileRows(): bool
    {
        return false;
    }

    /** Whether the file row follows the file's info line. */
    protected function fileRowsFollowLog(): bool
    {
        return false;
    }

    /** @return Result<never>|null */
    protected function itemFailure(TaskRunFile $file): ?Result
    {
        return null;
    }

    /**
     * Why the file sits out of its season's comparison, or null when it takes part. Such a file
     * is listed as *Skipped* and its value counts toward nothing.
     */
    protected function itemLeftOut(TaskRunFile $file): ?TaskSkip
    {
        return null;
    }

    /** @return list<string> */
    protected function fileLogDetails(TaskRunFile $file): array
    {
        return [];
    }

    /**
     * The streaming platform codes a file name is read for, which are every platform Tabularr
     * knows unless a finder lets the run name fewer.
     *
     * @return list<string>
     */
    protected function streamingPlatforms(): array
    {
        return ReleaseNames::DEFAULT_STREAMING_PLATFORMS;
    }

    /** Whether this run leaves the unknown value out of each season's comparison. */
    protected function ignoresUnknown(): bool
    {
        return $this->unknownValue() !== null && Cast::toBool(
            $this->taskRunOptions->get('ignore_unknown', self::DEFAULT_IGNORE_UNKNOWN),
            self::DEFAULT_IGNORE_UNKNOWN,
        );
    }

    /**
     * Whether Ignore Unknown left this file out of its season's comparison, which happens only
     * when the file's value is unknown and another file of the season has a known value.
     */
    protected function leftOutAsUnknown(TaskRunFile $file): bool
    {
        return $this->comparison?->ignores($this->fileValues[spl_object_id($file)] ?? '') === true;
    }

    /** Whether Ignore Unknown left a file of the season out of its comparison. */
    protected function seasonLeftOutUnknown(): bool
    {
        return $this->comparison?->leftOutAny === true;
    }

    /** Stores any task-specific batch metadata for a mixed season. */
    protected function markMixedBatch(BatchContext $batch): void {}

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::SEASON;
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        $this->groupIsFlagged = false;
        $this->flaggedGroupId = 0;
        $this->fileValues = [];
        $this->valueLabels = [];
        $this->labelsByValue = [];
        $this->comparison = null;
        $unknown = $this->unknownValue();
        $ignoreUnknown = $this->ignoresUnknown();
        $streamingPlatforms = $this->streamingPlatforms();
        $episodeLabels = $this->episodeLabelResolver?->labelsFor($batch->getTaskRunFiles()) ?? [];
        $distinctValues = [];
        $firstUnknownFile = null;
        foreach ($batch->getTaskRunFiles() as $file) {
            $result = $this->readFileValue($file, $episodeLabels, $streamingPlatforms)
                ->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                $batch->setOutcome($file, ProcessOutcome::failed()->withReport(FileReport::failure($result)));
                continue;
            }
            $leftOut = $this->itemLeftOut($file);
            if ($leftOut !== null) {
                $batch->setOutcome($file, ProcessOutcome::skipped()->withReport($leftOut));
                continue;
            }
            $value = $result->getValue();
            $this->fileValues[spl_object_id($file)] = $value;
            if (!$ignoreUnknown || $value !== $unknown) {
                $distinctValues[$value] = $value;
                $this->labelsByValue[$value] ??= $this->valueLabel($value, $file);
            } elseif ($firstUnknownFile === null) {
                $firstUnknownFile = $file;
            }
        }
        // A season whose every value is unknown has nothing to leave out, so it lists its one
        // value as a run without Ignore Unknown would.
        if ($this->labelsByValue === [] && $firstUnknownFile !== null && $unknown !== null) {
            $this->labelsByValue[$unknown] = $this->valueLabel($unknown, $firstUnknownFile);
        }
        $comparison = new SeasonValueComparison(array_values($this->fileValues), $ignoreUnknown ? $unknown : null);
        $this->comparison = $comparison;
        $this->valueLabels = array_values($this->labelsByValue);
        $this->reportSeason($batch, $comparison);
        if (!$comparison->isMixed) {
            foreach ($batch->getTaskRunFiles() as $file) {
                if ($batch->getOutcome($file) !== null) {
                    continue;
                }
                // An ignored file is skipped here as in a mixed season, since neither compares it.
                $reason = $this->uniformReason($file);
                $batch->setOutcome($file, $comparison->ignores($this->fileValues[spl_object_id($file)] ?? '')
                    ? ProcessOutcome::skipped()->withReport($reason)
                    : ProcessOutcome::unchanged($reason));
            }
            $batch->stopBatch();
            return;
        }

        $this->groupIsFlagged = true;
        $this->markMixedBatch($batch);
        /** @var array{titlePath?: string, seasonKey?: string} $meta */
        $meta = $batch->getBatchData();
        $titlePath = (string) ($meta['titlePath'] ?? '');
        $seasonKey = (string) ($meta['seasonKey'] ?? '');
        // The key is the season's unit key, so the mixed values land on the season's row.
        if ($titlePath !== '' && $seasonKey !== '') {
            $this->flaggedGroupId = $this->recordGroupResult(
                $titlePath . '|' . $seasonKey,
                basename($titlePath) . ': ' . $seasonKey,
                [$this->groupColumn() => implode($this->groupValueSeparator(), array_map($this->groupValueLabel(...), $distinctValues))],
            );
        }
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $failure = $this->itemFailure($taskRunFile);
        if ($failure !== null) {
            return $failure;
        }
        $leftOut = $this->itemLeftOut($taskRunFile);
        if ($leftOut !== null) {
            return ItemResult::skipped($leftOut);
        }
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(static::class));
        $line = $this->fileLogLine($taskRunFile);
        if ($line === null) {
            return ItemResult::unchanged($this->unmatchedReason($taskRunFile));
        }
        if (!$this->fileRowsFollowLog()) {
            $this->recordItemResult($taskRunFile);
        }
        $this->presenter->infoFilePath(
            $this->displayUtils->color('dark gray') . $taskRunFile->getRealPath() . $this->displayUtils->colorReset(),
        );
        $this->logger->info($line);
        foreach ($this->fileLogDetails($taskRunFile) as $detail) {
            $this->logger->verbose($detail);
        }
        if ($this->fileRowsFollowLog()) {
            $this->recordItemResult($taskRunFile);
        }
        $value = $this->fileValues[spl_object_id($taskRunFile)] ?? '';
        if ($this->comparison?->ignores($value) === true) {
            return ItemResult::skipped($this->unmatchedReason($taskRunFile));
        }
        if (!($this->comparison?->matches($value) ?? false)) {
            return ItemResult::unchanged($this->unmatchedReason($taskRunFile));
        }
        return Result::successWithObject(ProcessOutcome::matched()->withReport($this->matchReport($taskRunFile)), $this->matchedMessage(), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(static::class));
    }

    /**
     * The season's row: a season of one value reads as its files do, and a mixed season counts its
     * values and lists them, as "The season's episodes have 3 release groups". The row reads its
     * first file the comparison counts, because a file the comparison leaves out, as Ignore Unknown
     * leaves out a file with no value, has a sentence about itself rather than about the season.
     */
    private function reportSeason(BatchContext $batch, SeasonValueComparison $comparison): void
    {
        $mixed = $comparison->isMixed;
        $first = null;
        foreach ($batch->getTaskRunFiles() as $file) {
            $value = $this->fileValues[spl_object_id($file)] ?? null;
            if ($value !== null && ($first === null || !$comparison->ignores($value))) {
                $first = $file;
                if (!$comparison->ignores($value)) {
                    break;
                }
            }
        }
        if ($first === null) {
            return;
        }
        if (!$mixed) {
            // The summary names the season's one value, so the row repeats it in no detail.
            $this->reportUnit($first, FileReport::summary($this->uniformReason($first)->report()->summary));
            return;
        }
        $this->reportUnit($first, FileReport::summary("The season's episodes have " . CountFormatter::format(count($this->valueLabels)) . ' ' . $this->valueNouns())
            ->withDetail(FileReportDetail::tags(ucfirst('season ' . $this->valueNouns()), TitleComparisonReport::tags($this->valueLabels), FileReportTagTone::Fact)));
    }

    /** Records the file's columns under the task's uniform-season policy. */
    private function recordItemResult(TaskRunFile $file): void
    {
        if ($this->groupIsFlagged || $this->recordsUniformFileRows()) {
            $this->recordFileResult($file, $this->flaggedGroupId > 0 ? $this->flaggedGroupId : null, $this->fileResultValues($file));
        }
    }

}

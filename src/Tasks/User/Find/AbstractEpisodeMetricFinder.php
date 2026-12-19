<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\BitrateFormatter;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\ComparesSeasonFilesInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;

/** Computes season averages and per-file deviations for one episode measurement. */
abstract class AbstractEpisodeMetricFinder extends AbstractBatchProcessor implements ComparesSeasonFilesInterface
{
    /** @var array{bitrate: int, filesize: int, duration: float} */
    private array $groupAverages = ['bitrate' => 0, 'filesize' => 0, 'duration' => 0.0];

    /** @var list<array{bitrate: int, filesize: int, duration: float}> */
    private array $itemMetrics = [];

    /** Whether any file in the batch exceeded the deviation threshold. */
    private bool $groupIsFlagged = false;

    private int $flaggedGroupId = 0;

    /**
     * An episode more than half the average away. A value cannot fall further below an average
     * than the whole of it, so a low episode is never flagged at 1.0 or above.
     */
    public const float DEFAULT_DEVIATION_RATIO = 0.5;

    /** Off, so a run lists the low episodes a cut or broken file leaves, as the duration finder does. */
    public const bool DEFAULT_FLAG_LARGER_TOO = false;

    /** Three episodes, so one outlier cannot be half of the average it is measured against. */
    public const int DEFAULT_MIN_SEASON_SIZE = 3;

    #[SkipReason(when: 'The run selects fewer episodes of the season than *Minimum Season Episodes*, so none of them is compared.')]
    private const string SMALL_SEASON = 'The run selects {episodes} of the season, fewer than the minimum of {minimum}';

    #[SkipReason(when: 'The media information records no value to compare for the file, so the season average leaves it out.', blocked: true)]
    private const string NO_VALUE = 'The file has no {measure}';

    #[SkipReason(when: 'The file sits above the season average by more than *Deviation from Season Average* times that average, and the option that flags such an episode is off, so it is not flagged.')]
    private const string ABOVE = '{measure} {value}, above the season\'s {average}';

    #[SkipReason(when: 'The file differs from the season average by no more than *Deviation from Season Average* times that average.')]
    private const string WITHIN = '{measure} {value}, within {limit}% of the season\'s {average}';

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly MediaInfoService  $mediainfoService,
        private readonly ByteFormatter     $byteFormatter,
        private readonly DisplayUtils      $displayUtils,
        private readonly BatchLogPresenter $presenter,
        private readonly TaskRunOptions    $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @return 'filesize'|'bitrate' */
    abstract protected function comparisonMetric(): string;

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::SEASON;
    }

    /** Read live, because one worker drains many jobs and this must not be latched. */
    private function minSeasonSize(): int
    {
        return max(1, Cast::toInt(
            $this->taskRunOptions->get('min_season_size', self::DEFAULT_MIN_SEASON_SIZE),
            self::DEFAULT_MIN_SEASON_SIZE,
        ));
    }

    /**
     * Whether a positive measurement differs from its season average beyond the configured ratio.
     */
    private function isAbnormal(int $value, int $average): bool
    {
        if ($value <= 0) {
            return false;
        }
        $threshold = $average * $this->deviationRatio();
        return $this->flagsLarger()
            ? abs($value - $average) > $threshold
            : $average - $value > $threshold;
    }

    /** Read live, because one worker drains many jobs and this must not be latched. */
    private function flagsLarger(): bool
    {
        return Cast::toBool(
            $this->taskRunOptions->get('flag_larger_too', self::DEFAULT_FLAG_LARGER_TOO),
            self::DEFAULT_FLAG_LARGER_TOO,
        );
    }

    /** Read live, because one worker drains many jobs and this must not be latched. */
    private function deviationRatio(): float
    {
        return Cast::toFloat(
            $this->taskRunOptions->get('deviation_ratio', self::DEFAULT_DEVIATION_RATIO),
            self::DEFAULT_DEVIATION_RATIO,
        );
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->groupAverages = ['bitrate' => 0, 'filesize' => 0, 'duration' => 0];
        $this->itemMetrics = [];
        $this->groupIsFlagged = false;
        $this->flaggedGroupId = 0;

        if (count($batch->getTaskRunFiles()) < $this->minSeasonSize()) {
            $report = TaskSkip::of(
                self::SMALL_SEASON,
                episodes: CountFormatter::withNoun(count($batch->getTaskRunFiles()), 'episode', 'episodes'),
                minimum: CountFormatter::format($this->minSeasonSize()),
            );
            foreach ($batch->getTaskRunFiles() as $file) {
                $batch->setOutcome($file, ProcessOutcome::skipped()->withReport($report));
            }
            $batch->stopBatch();
            return;
        }

        $sumBitrate = 0;
        $sumFilesize = 0;
        $sumDuration = 0.0;
        $count = 0;

        foreach ($batch->getTaskRunFiles() as $taskRunFile) {
            $taskRunFile->setItemDataValue('mediaInfoFailure', null);
            $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
                ->log($this->resultHandler, __METHOD__);
            if ($mediainfoResult->isFailure()) {
                $taskRunFile->setItemDataValue('mediaInfoFailure', $mediainfoResult);
                $failure = Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult)
                    ->log($this->resultHandler, __METHOD__);
                $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::failure($failure)));
                continue;
            }
            $general = $mediainfoResult->getValue()->general;
            $bitrate = $general->overallBitRate ?? 0;
            $filesize = $general->fileSize ?? 0;
            $duration = $general->duration ?? 0.0;

            $value = $this->comparisonMetric() === 'filesize' ? $filesize : $bitrate;
            if ($value <= 0) {
                continue;
            }

            $taskRunFile->setItemDataValue('bitrate', $bitrate);
            $taskRunFile->setItemDataValue('filesize', $filesize);
            $taskRunFile->setItemDataValue('duration', $duration);

            $sumBitrate += $bitrate;
            $sumFilesize += $filesize;
            $sumDuration += $duration;
            $count++;

            /** @var array{bitrate: int, filesize: int, duration: float} $itemMetricsEntry */
            $itemMetricsEntry = [
                'bitrate'  => $bitrate,
                'filesize' => $filesize,
                'duration' => $duration,
            ];
            $this->itemMetrics[] = $itemMetricsEntry;
        }

        if ($count > 0) {
            // The mean is the sum over the count, rather than a running pairwise mean.
            $this->groupAverages = [
                'bitrate'  => (int) round($sumBitrate / $count),
                'filesize' => (int) round($sumFilesize / $count),
                'duration' => $sumDuration / $count,
            ];

            // Decide whether any item in this group exceeds the threshold.
            foreach ($this->itemMetrics as $metrics) {
                if ($this->isAbnormal($metrics[$this->comparisonMetric()], $this->groupAverages[$this->comparisonMetric()])) {
                    $this->groupIsFlagged = true;
                    break;
                }
            }
        }

        $batch->setBatchDataValue('averageBitrate', $this->groupAverages['bitrate']);
        $batch->setBatchDataValue('averageFilesize', $this->groupAverages['filesize']);
        $batch->setBatchDataValue('averageDuration', $this->groupAverages['duration']);

        // Build group_key and group_label from the batch metadata.
        $meta = $batch->getBatchData();
        $titlePath = Cast::toString($meta['titlePath'] ?? '');
        $seasonKey = Cast::toString($meta['seasonKey'] ?? '');
        $groupKey = ($titlePath !== '' && $seasonKey !== '') ? $titlePath . '|' . $seasonKey : '';

        $groupLabel = null;
        if ($titlePath !== '' && $seasonKey !== '') {
            $showName = basename($titlePath);
            $seasonNum = $seasonKey;
            $groupLabel = $showName . ': ' . $seasonNum;
        }

        // Always record the group result, flagged or not, so the table has context.
        if ($groupKey !== '') {
            $this->flaggedGroupId = $this->recordGroupResult($groupKey, $groupLabel, [
                'average_bitrate'  => $this->groupAverages['bitrate'],
                'average_filesize' => $this->groupAverages['filesize'],
                'average_duration' => $this->groupAverages['duration'],
            ]);
        }
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $failure = $taskRunFile->getItemDataValue('mediaInfoFailure');
        if ($failure instanceof Result && $failure->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($failure);
        }
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(static::class));
        $batch = $this->getCurrentBatchContext();
        $averageBitrate = Cast::toInt($batch->getBatchDataValue('averageBitrate'), 0);
        $averageFilesize = Cast::toInt($batch->getBatchDataValue('averageFilesize'), 0);
        $averageDuration = Cast::toFloat($batch->getBatchDataValue('averageDuration'), 0.0);

        $bitrate = Cast::toInt($taskRunFile->getItemDataValue('bitrate'), 0);
        $filesize = Cast::toInt($taskRunFile->getItemDataValue('filesize'), 0);
        $duration = Cast::toFloat($taskRunFile->getItemDataValue('duration'), 0.0);

        $metric = $this->comparisonMetric();
        $value = $metric === 'filesize' ? $filesize : $bitrate;
        $average = $this->groupAverages[$metric];

        // The deviation uses the same measurement as the matching decision.
        $deviationPct = null;
        if ($average > 0) {
            $deviationPct = round((($value - $average) / $average) * 100, 2);
        }

        // Record a per-file result for every item in a flagged group.
        if ($this->groupIsFlagged && $this->flaggedGroupId > 0) {
            $fileValues = [];
            if ($deviationPct !== null) {
                $fileValues['deviation_pct'] = $deviationPct;
            }
            $this->recordFileResult($taskRunFile, $this->flaggedGroupId, $fileValues);
        }

        if ($this->isAbnormal($value, $average)) {
            $report = TitleComparisonReport::deviation($metric, $value, $average);
            $this->presenter->infoFilePath(
                $this->displayUtils->color("dark gray")
                . $taskRunFile->getRealPath()
                . $this->displayUtils->colorReset(),
            );
            $this->logger->info(
                'The file has a bitrate of ' . BitrateFormatter::formatKilobits($bitrate) . ', a size of ' . $this->byteFormatter->formatMegabytes($filesize) . ', and a duration of ' . DurationFormatter::words((int) round($duration)) . '.',
            );
            $this->logger->verbose(
                str_pad('Average:', 10)
                . str_pad(BitrateFormatter::formatKilobits($averageBitrate), 15)
                . str_pad('Average:', 10)
                . str_pad($this->byteFormatter->formatMegabytes($averageFilesize), 15)
                . str_pad('Average:', 10)
                . str_pad(DurationFormatter::runtime($averageDuration), 15),
            );

            return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'Abnormal episode.', LogLevel::Debug)->withCategory(LogCategory::forClass(static::class));
        }

        // A non-abnormal episode in a flagged group is still recorded above, for context.
        // It counts as up to date rather than as a match.
        return ItemResult::unchanged($this->normalSkip($metric, $value, $average));
    }

    /**
     * Says why an episode is not abnormal, in the words of the option that decided it.
     *
     * @param 'filesize'|'bitrate' $metric
     */
    private function normalSkip(string $metric, int $value, int $average): TaskSkip
    {
        $measure = $metric === 'filesize' ? 'size' : 'bitrate';
        if ($value <= 0) {
            return TaskSkip::of(self::NO_VALUE, measure: $measure);
        }
        $valueText = TitleComparisonReport::measurement($metric, $value);
        $averageText = TitleComparisonReport::measurement($metric, $average);
        // An episode the off option leaves unflagged reads as a plain comparison, so the result
        // neither names the option nor reads like a finding. One within the limit reads as within
        // it, whichever way the option is set.
        if ($value - $average > $average * $this->deviationRatio()) {
            return TaskSkip::of(self::ABOVE, measure: ucfirst($measure), value: $valueText, average: $averageText);
        }

        return TaskSkip::of(
            self::WITHIN,
            measure: ucfirst($measure),
            value: $valueText,
            limit: TitleComparisonReport::percent($this->deviationRatio() * 100),
            average: $averageText,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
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
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;

#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Abnormal', 'related' => 'Season peer', 'not_match' => 'Normal'],
    key          : 'b7aeb8e3',
    label        : 'Find Abnormal Episode Duration',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists episode files whose duration differs from the trimmed season average beyond the configured limit.',
    icon         : 'fa-clock',
    category     : 'find',
    defaults     : [
        'check_file_use'   => false,
        'skip_processed'   => false,
        'include_extensions'     => ['@video'],
        'deviation_ratio'  => self::DEFAULT_DEVIATION_RATIO,
        'outlier_ratio'  => self::DEFAULT_OUTLIER_RATIO,
        'flag_longer_too'  => self::DEFAULT_FLAG_LONGER_TOO,
        'exclude_paths'    => SpecialsPathFilter::EXCLUDE_PATHS,
        'min_season_size'  => self::DEFAULT_MIN_SEASON_SIZE,
    ],
    optionsSchema: [
        [
            'key'         => 'deviation_ratio',
            'type'        => 'number',
            'label'       => 'Deviation from Season Average',
            'description' => 'An episode is flagged when its duration differs from the season average by more than this share of that average. At 0.5, a short episode is flagged when it runs under half the average.',
            'min'         => 0,
            'step'        => 0.05,
            'unit'        => 'of the average',
        ],
        [
            'key'         => 'flag_longer_too',
            'type'        => 'checkbox',
            'label'       => 'Flag Longer Episodes Too',
            'description' => 'Episodes with outlier durations in either direction are flagged. When the option is off, only episodes that are too short are flagged, which finds files that were cut off early.',
        ],
        [
            'key'         => 'outlier_ratio',
            'type'        => 'number',
            'label'       => 'Excluded Outlier Share',
            'description' => 'This share of the sorted durations is discarded at each end, rounded down to whole episodes, so a double-length finale does not skew the average. At 0.1, a season of fewer than 10 episodes discards none.',
            'min'         => 0,
            'max'         => 0.49,
            'step'        => 0.05,
            'unit'        => 'of the episodes',
        ],
        [
            'key'         => 'min_season_size',
            'type'        => 'number',
            'label'       => 'Minimum Season Episodes',
            'description' => 'A season is skipped when the run selects fewer of its episodes than this, because an average of one or two episodes says nothing about either.',
            'min'         => 1,
            'unit'        => 'episodes',
        ],
    ],
    resultColumns: [
        ['key' => 'trimmed_mean_duration', 'label' => 'Trimmed Mean Duration', 'type' => 'seconds', 'scope' => 'group'],
        ['key' => 'duration_deviation_pct', 'label' => 'Duration Deviation %', 'type' => 'decimal', 'scope' => 'file'],
    ],
    resultLayout: [
        ['column' => 'general.duration'],
        ['result' => 'trimmed_mean_duration'],
        ['result' => 'duration_deviation_pct'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A file with no stored media information, or one changed since it was read' => [ExternalTool::MediaInfo],
        'A file MediaInfo reads no tracks from' => [ExternalTool::Ffprobe],
    ],
)]
class FindAbnormalEpisodeDuration extends AbstractBatchProcessor implements ComparesSeasonFilesInterface
{
    /** Half an episode away from the season average. */
    public const float DEFAULT_DEVIATION_RATIO = 0.5;

    /** Trim ten percent from each end of the sorted durations before taking the mean. */
    public const float DEFAULT_OUTLIER_RATIO = 0.1;

    /** This hunts short episodes alone. An `abs()` would make it hunt long ones too. */
    public const bool DEFAULT_FLAG_LONGER_TOO = false;

    /** Three episodes, so one outlier cannot be half of the average it is measured against. */
    public const int DEFAULT_MIN_SEASON_SIZE = 3;

    #[SkipReason(when: 'The run selects fewer episodes of the season than *Minimum Season Episodes*, so none of them is compared.')]
    private const string SMALL_SEASON = 'The run selects {episodes} of the season, fewer than the minimum of {minimum}';

    #[SkipReason(when: 'The media information records no duration for the file, so the season average leaves it out.', blocked: true)]
    private const string NO_VALUE = 'The file has no duration';

    #[SkipReason(when: 'The season average is under a second, or *Excluded Outlier Share* discards every duration.', blocked: true)]
    private const string NO_AVERAGE = 'No season average to compare with';

    #[SkipReason(when: 'The episode runs longer than the season average by more than *Deviation from Season Average* times that average, and *Flag Longer Episodes Too* is off, so it is not flagged.')]
    private const string LONGER = 'Duration {value}, above the season\'s {average}';

    #[SkipReason(when: 'The episode differs from the season average by no more than *Deviation from Season Average* times that average.')]
    private const string WITHIN = 'Duration {value}, within {limit}% of the season\'s {average}';

    private int $resultGroupId = 0;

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

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        $this->resultGroupId = 0;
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

        $outlierRatio = Cast::toFloat(
            $this->taskRunOptions->get('outlier_ratio', self::DEFAULT_OUTLIER_RATIO),
            self::DEFAULT_OUTLIER_RATIO,
        );

        $durations = [];
        $averagedItems = [];

        $sumBitrate = 0;
        $sumFilesize = 0;
        $measuredCount = 0;
        $averageDuration = 0;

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

            $taskRunFile->setItemDataValue('bitrate', $bitrate);
            $taskRunFile->setItemDataValue('filesize', $filesize);
            $taskRunFile->setItemDataValue('duration', $duration);

            if ($duration > 0) {
                $durations[] = $duration;
                // Sum here and divide once below. A pairwise running mean weights the last
                // episode most and halves a lone one.
                $sumBitrate += $bitrate;
                $sumFilesize += $filesize;
                $measuredCount++;
            }
        }

        // Calculate the trimmed mean of the durations.
        if (!empty($durations)) {
            sort($durations);
            $count = count($durations);
            $trimCount = (int) ($count * $outlierRatio); // Number of items to trim from each end
            $trimmedDurations = array_slice($durations, $trimCount, $count - 2 * $trimCount);

            // Calculate the average duration from the trimmed data.
            $averageDuration = !empty($trimmedDurations) ? (int) (array_sum($trimmedDurations) / count($trimmedDurations)) : 0;
        }

        $averageBitrate = $measuredCount > 0 ? (int) round($sumBitrate / $measuredCount) : 0;
        $averageFilesize = $measuredCount > 0 ? (int) round($sumFilesize / $measuredCount) : 0;

        $batch->setBatchDataValue('averageBitrate', $averageBitrate);
        $batch->setBatchDataValue('averageFilesize', $averageFilesize);
        $batch->setBatchDataValue('averageDuration', $averageDuration);

        $meta = $batch->getBatchData();
        $titlePath = Cast::toString($meta['titlePath'] ?? '');
        $seasonKey = Cast::toString($meta['seasonKey'] ?? '');
        if ($titlePath !== '' && $seasonKey !== '') {
            $this->resultGroupId = $this->recordGroupResult(
                $titlePath . '|' . $seasonKey,
                basename($titlePath) . ': ' . $seasonKey,
                ['trimmed_mean_duration' => $averageDuration],
            );
        }
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $failure = $taskRunFile->getItemDataValue('mediaInfoFailure');
        if ($failure instanceof Result && $failure->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($failure);
        }
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $thresholdDuration = Cast::toFloat(
            $this->taskRunOptions->get('deviation_ratio', self::DEFAULT_DEVIATION_RATIO),
            self::DEFAULT_DEVIATION_RATIO,
        );
        $flagLongerToo = Cast::toBool(
            $this->taskRunOptions->get('flag_longer_too', self::DEFAULT_FLAG_LONGER_TOO),
            self::DEFAULT_FLAG_LONGER_TOO,
        );

        $batch = $this->getCurrentBatchContext();
        $averageBitrate = Cast::toInt($batch->getBatchDataValue('averageBitrate'));
        $averageFilesize = Cast::toInt($batch->getBatchDataValue('averageFilesize'));
        $averageDuration = Cast::toFloat($batch->getBatchDataValue('averageDuration'));

        $bitrate = Cast::toInt($taskRunFile->getItemDataValue('bitrate'));
        $filesize = Cast::toInt($taskRunFile->getItemDataValue('filesize'));
        $duration = Cast::toFloat($taskRunFile->getItemDataValue('duration'));

        if ($duration <= 0) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_VALUE));
        }

        $threshold = $averageDuration * $thresholdDuration;

        $isAbnormal = $flagLongerToo
            ? abs($duration - $averageDuration) > $threshold
            : $duration < $averageDuration - $threshold;

        if ($isAbnormal) {
            $report = TitleComparisonReport::deviation('duration', $duration, $averageDuration);
            $deviationPct = $averageDuration > 0
                ? round((($duration - $averageDuration) / $averageDuration) * 100, 2)
                : null;
            $this->recordFileResult(
                $taskRunFile,
                $this->resultGroupId > 0 ? $this->resultGroupId : null,
                $deviationPct === null ? [] : ['duration_deviation_pct' => $deviationPct],
            );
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
            return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'Abnormal duration.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        return ItemResult::unchanged($this->normalSkip($duration, $averageDuration, $thresholdDuration));
    }

    /** Says why an episode is not abnormal, in the words of the option that decided it. */
    private function normalSkip(float $duration, float $average, float $ratio): TaskSkip
    {
        $value = TitleComparisonReport::measurement('duration', $duration);
        $averageText = TitleComparisonReport::measurement('duration', $average);
        if ($average <= 0) {
            return TaskSkip::of(self::NO_AVERAGE);
        }
        // An episode the off option leaves unflagged reads as a plain comparison, so the result
        // neither names the option nor reads like a finding. One within the limit reads as within
        // it, whichever way the option is set.
        if ($duration - $average > $average * $ratio) {
            return TaskSkip::of(self::LONGER, value: $value, average: $averageText);
        }

        return TaskSkip::of(self::WITHIN, value: $value, limit: TitleComparisonReport::percent($ratio * 100), average: $averageText);
    }
}

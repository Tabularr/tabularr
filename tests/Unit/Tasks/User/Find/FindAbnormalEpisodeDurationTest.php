<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Find\FindAbnormalEpisodeDuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * FindAbnormalEpisodeDuration flags episodes whose duration is an outlier against the
 * season's trimmed-mean duration. By default it hunts only SHORT episodes
 * (`$duration < $average - $threshold`); `flag_longer_too` switches to a symmetric
 * `abs()` test that also catches over-long episodes.
 */
final class FindAbnormalEpisodeDurationTest extends TestCase
{
    private function silentPresenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $config->method('getStringSetting')->willReturnArgument(1);

        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );

        return new BatchLogPresenter($logger, self::createStub(ProcessState::class));
    }

    /** @param array<string, float> $durationByPath maps a file path to its duration (seconds) */
    private function mediainfoService(array $durationByPath): MediaInfoService
    {
        $metrics = [];
        foreach ($durationByPath as $path => $duration) {
            $metrics[$path] = ['bitrate' => 3_000_000, 'filesize' => 1_000_000, 'duration' => $duration];
        }

        return $this->mediainfoServiceForMetrics($metrics);
    }

    /**
 * The same stub with every measured field under the test's control.
 *
 * @param array<string, array{bitrate: int, filesize: int, duration: float}> $metricsByPath
 */
    private function mediainfoServiceForMetrics(array $metricsByPath): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            static function (TaskRunFile $item) use ($metricsByPath): Result {
                $metrics = $metricsByPath[$item->getRealPath()] ?? null;
                if ($metrics === null) {
                    return Result::databaseFailure('no mediainfo for ' . $item->getRealPath());
                }

                $record = new MediaInfoRecord(
                    general: new MediaInfoGeneral(
                        fileSize: $metrics['filesize'],
                        duration: $metrics['duration'],
                        overallBitRate: $metrics['bitrate'],
                    ),
                );
                return Result::successWithObject($record, 'ok');
            },
        );
        return $service;
    }

    /**
 * @param array<string, float> $durationByPath
 * @param array<string, mixed> $options
 */
    private function runBatch(array $durationByPath, array $options = []): BatchContext
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $masterOptions->method('isRemoveTempTracks')->willReturn(false);

        $runOptions = new TaskRunOptions();
        // The math is measured on seasons of any size, so the season minimum is off here.
        $runOptions->initialize($options + ['min_season_size' => 1]);

        $task = new FindAbnormalEpisodeDuration(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoService($durationByPath),
            new ByteFormatter(),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            $runOptions,
        );

        $items = array_map(static fn(string $p): TaskRunFile => new TaskRunFile($p), array_keys($durationByPath));
        $batch = new BatchContext($items);
        $task->processBatch($batch);
        return $batch;
    }

    private function assertMatched(BatchContext $batch, string $path, bool $expected): void
    {
        $target = null;
        foreach ($batch->getTaskRunFiles() as $item) {
            if ($item->getRealPath() === $path) {
                $target = $item;
            }
        }
        self::assertNotNull($target, "item $path must survive exclusion");
        $outcome = $batch->getOutcome($target);
        self::assertInstanceOf(ProcessOutcome::class, $outcome, "item $path must have an outcome");
        self::assertSame($expected, $outcome->matched, "matched state for $path");
    }

    // Durations chosen so the trimmed mean (trim 0 at 3 items) is a round number.
    private const string SHORT = '/library/Show/Season 01/Show S01E01.mkv';
    private const string MID_A = '/library/Show/Season 01/Show S01E02.mkv';
    private const string MID_B = '/library/Show/Season 01/Show S01E03.mkv';
    private const string LONG_A = '/library/Show/Season 01/Show S01E04.mkv';
    private const string LONG_B = '/library/Show/Season 01/Show S01E05.mkv';

    public function testDefaultRatioLeavesTheBoundaryShortEpisodeUnflagged(): void
    {
        // 700/1750/1750 -> average 1400; default ratio 0.5 -> threshold 700 -> cutoff
        // 700. The 700s episode sits exactly on the cutoff and strict `<` keeps it in.
        $batch = $this->runBatch([self::SHORT => 700.0, self::MID_A => 1750.0, self::MID_B => 1750.0]);

        $this->assertMatched($batch, self::SHORT, false);
    }

    public function testLoweringTheRatioFlagsTheShortEpisode(): void
    {
        // ratio 0.4 -> threshold 560 -> cutoff 840; the 700s episode is now below it.
        $batch = $this->runBatch(
            [self::SHORT => 700.0, self::MID_A => 1750.0, self::MID_B => 1750.0],
            ['deviation_ratio' => 0.4],
        );

        $this->assertMatched($batch, self::SHORT, true);
    }

    public function testALongEpisodeIsIgnoredByDefault(): void
    {
        // 1400/1400/3200 -> average 2000; default hunts short only, so the 3200s
        // outlier is left alone.
        $batch = $this->runBatch([self::SHORT => 1400.0, self::MID_A => 1400.0, self::MID_B => 3200.0]);

        $this->assertMatched($batch, self::MID_B, false);
    }

    public function testFlagLongerTooCatchesTheOverLongEpisode(): void
    {
        // Same season, symmetric test on: abs(3200-2000)=1200 > threshold 1000 -> match.
        $batch = $this->runBatch(
            [self::SHORT => 1400.0, self::MID_A => 1400.0, self::MID_B => 3200.0],
            ['flag_longer_too' => true],
        );

        $this->assertMatched($batch, self::MID_B, true);
        // The average-length episodes are still not outliers in either direction.
        $this->assertMatched($batch, self::SHORT, false);
    }

    // What the pass WRITES

    // Only `duration` is on the flagging path. The bitrate and filesize this task also
    // records. And the two different averaging rules it uses for them. Can stop being
    // written with every verdict above still correct.

    private function itemAt(BatchContext $batch, string $path): TaskRunFile
    {
        foreach ($batch->getTaskRunFiles() as $item) {
            if ($item->getRealPath() === $path) {
                return $item;
            }
        }

        self::fail("item {$path} must be in the batch");
    }

    /**
 * @param array<string, array{bitrate: int, filesize: int, duration: float}> $metricsByPath
 * @param array<string, mixed> $options
 */
    private function runBatchWithMetrics(array $metricsByPath, array $options = []): BatchContext
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $masterOptions->method('isRemoveTempTracks')->willReturn(false);

        $runOptions = new TaskRunOptions();
        // The math is measured on seasons of any size, so the season minimum is off here.
        $runOptions->initialize($options + ['min_season_size' => 1]);

        $task = new FindAbnormalEpisodeDuration(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoServiceForMetrics($metricsByPath),
            new ByteFormatter(),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            $runOptions,
        );

        $items = array_map(static fn(string $p): TaskRunFile => new TaskRunFile($p), array_keys($metricsByPath));
        $batch = new BatchContext($items);
        $task->processBatch($batch);
        return $batch;
    }

    public function testEveryMeasuredFieldIsRecordedOnTheItemItCameFrom(): void
    {
        $batch = $this->runBatchWithMetrics([
            self::SHORT => ['bitrate' => 1_500_000, 'filesize' => 700_000, 'duration' => 700.0],
            self::MID_A => ['bitrate' => 4_500_000, 'filesize' => 2_100_000, 'duration' => 1750.0],
        ]);

        $short = $this->itemAt($batch, self::SHORT);
        self::assertSame(1_500_000, $short->getItemDataValue('bitrate'));
        self::assertSame(700_000, $short->getItemDataValue('filesize'));
        self::assertSame(700.0, $short->getItemDataValue('duration'));
    }

    /**
     * Bitrate and filesize are a plain arithmetic mean: every episode weighs the same.
     * A pairwise fold `(running + next) / 2` per episode, started from zero, weights
     * the last episode most and lands 1000/2000/3000 on 2125. Sibling
     * `FindAbnormalEpisodeSize` holds the same shape.
 */
    public function testBitrateAndFilesizeAverageEveryEpisodeEqually(): void
    {
        $batch = $this->runBatchWithMetrics([
            self::SHORT => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1000.0],
            self::MID_A => ['bitrate' => 2000, 'filesize' => 2000, 'duration' => 1000.0],
            self::MID_B => ['bitrate' => 3000, 'filesize' => 3000, 'duration' => 1000.0],
        ]);

        // (1000 + 2000 + 3000) / 3 = 2000. The pairwise fold gave 0 to 500 to 1250 to 2125.
        self::assertSame(2000, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(2000, $batch->getBatchDataValue('averageFilesize'));
    }

    /**
 * The outlier FIRST, which is where the pairwise fold did its worst damage: it opened
 * from zero, so the opening episode only ever reached the average at half its weight
 * and every later episode diluted it again. 6000/1000/1000 folded to 1500. Below the
 * two ordinary episodes. Where the arithmetic mean is 2667, above them. A mean that
 * does not depend on arrival order is what makes the printed season average mean anything.
 */
    public function testAnOutlierFirstEpisodeCarriesItsFullWeightIntoTheAverage(): void
    {
        $batch = $this->runBatchWithMetrics([
            self::SHORT => ['bitrate' => 6000, 'filesize' => 6000, 'duration' => 1000.0],
            self::MID_A => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1000.0],
            self::MID_B => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1000.0],
        ]);

        // (6000 + 1000 + 1000) / 3 = 2666.67, rounded to 2667. The fold gave 0 to 3000 to 2000 to 1500.
        self::assertSame(2667, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(2667, $batch->getBatchDataValue('averageFilesize'));
    }

    /**
 * Nearest, in BOTH directions. Which takes two seasons, because one only ever proves
 * the half it happens to sit on. 2666.67 above rounds up and rules out truncation;
 * 1333.33 here rounds down and rules out `ceil()`. With only the first, replacing
 * `round()` with `ceil()` changes nothing observable and the mean is silently a ceiling.
 */
    public function testTheAverageRoundsToTheNearestIntegerAndNotAlwaysUpwards(): void
    {
        $batch = $this->runBatchWithMetrics([
            self::SHORT => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1000.0],
            self::MID_A => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1000.0],
            self::MID_B => ['bitrate' => 2000, 'filesize' => 2000, 'duration' => 1000.0],
        ]);

        // (1000 + 1000 + 2000) / 3 = 1333.33 -> 1333. A ceiling would report 1334.
        self::assertSame(1333, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(1333, $batch->getBatchDataValue('averageFilesize'));
    }

    /**
 * A season in which NOTHING was measured averages to zero. And gets there without
 * dividing by the count it does not have.
 *
 * The count guard is the whole reason the sum/count form needs one, and it is the branch
 * no other test in this file enters: every season above has at least one episode with a
 * duration. Widening `$measuredCount > 0` to `>= 0` is a `DivisionByZeroError` on a real
 * library the moment a season's probes all come back empty. A broken mount, a directory
 * of stubs. Which is exactly when a finder is being run. The zero it falls back to is
 * asserted for the same reason: it is what the deviation test below reads.
 */
    public function testASeasonWithNothingMeasuredAveragesToZeroRatherThanDividingByIt(): void
    {
        $batch = $this->runBatchWithMetrics([
            self::SHORT => ['bitrate' => 5_000_000, 'filesize' => 5_000_000, 'duration' => 0.0],
            self::MID_A => ['bitrate' => 3_000_000, 'filesize' => 3_000_000, 'duration' => 0.0],
        ]);

        self::assertSame(0, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(0, $batch->getBatchDataValue('averageFilesize'));
        self::assertSame(0, $batch->getBatchDataValue('averageDuration'));
    }

    /**
 * A one-episode season averages to that episode, not to half of it. The pairwise fold
 * started from zero and halved the only measurement it ever saw, so the single episode
 * read as twice the season average and any deviation ratio judged it against a number
 * no file in the season had.
 */
    public function testASingleEpisodeSeasonAveragesToThatEpisode(): void
    {
        $batch = $this->runBatchWithMetrics([
            self::SHORT => ['bitrate' => 4000, 'filesize' => 4000, 'duration' => 1000.0],
        ]);

        self::assertSame(4000, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(4000, $batch->getBatchDataValue('averageFilesize'));
    }

    /**
 * Duration is the one measurement that gets a real (trimmed) mean, and the trim is what
 * keeps one freak-length special from moving the cutoff for the whole season. At the
 * default 10% over five episodes the trim count is 0, so nothing is dropped; at 30% it
 * is 1 from EACH end, which is what removes the outlier at both extremes.
 */
    public function testTheDurationMeanTrimsBothEndsBeforeAveraging(): void
    {
        $metrics = [
            self::SHORT => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 100.0],
            self::MID_A => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1000.0],
            self::MID_B => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1100.0],
            self::LONG_A => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1200.0],
            self::LONG_B => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 9000.0],
        ];

        // Default trim 0.1 over 5 items to (int)(5 * 0.1) = 0 trimmed, so all five average:
        // (100 + 1000 + 1100 + 1200 + 9000) / 5 = 2480.
        self::assertSame(2480, $this->runBatchWithMetrics($metrics)->getBatchDataValue('averageDuration'));
    }

    /**
 * The trim itself, with the durations fed in an order that is NOT sorted. Because the
 * slice takes the middle of a SORTED list, and against pre-sorted input a missing sort
 * is invisible. At 30% over five episodes the trim count is 1, so the shortest and the
 * longest are both dropped and the mean is over the three that remain.
 */
    public function testAHighTrimDropsTheExtremeAtEachEndOfTheSortedDurations(): void
    {
        $batch = $this->runBatchWithMetrics(
            [
                self::SHORT  => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1200.0],
                self::MID_A  => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 100.0],
                self::MID_B  => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 9000.0],
                self::LONG_A => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1000.0],
                self::LONG_B => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1100.0],
            ],
            ['outlier_ratio' => 0.3],
        );

        // Sorted: 100, 1000, 1100, 1200, 9000 to drop one from each end to 1000, 1100, 1200
        // to 3300 / 3 = 1100. In arrival order the same slice would take 100, 9000, 1000.
        self::assertSame(1100, $batch->getBatchDataValue('averageDuration'));
    }

    /**
 * An episode with no duration at all contributes to neither average. A zero-length
 * probe result is a missing measurement, and letting it in would pull the cutoff down
 * for every other episode in the season.
 */
    public function testAZeroDurationEpisodeIsLeftOutOfEveryAverage(): void
    {
        $batch = $this->runBatchWithMetrics([
            self::SHORT => ['bitrate' => 9_999_999, 'filesize' => 9_999_999, 'duration' => 0.0],
            self::MID_A => ['bitrate' => 1000, 'filesize' => 1000, 'duration' => 1000.0],
            self::MID_B => ['bitrate' => 3000, 'filesize' => 3000, 'duration' => 1000.0],
        ]);

        // Only the two real episodes are averaged: (1000 + 3000) / 2 = 2000. The 9,999,999
        // the zero-duration probe reported never touches the season's numbers.
        self::assertSame(2000, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(2000, $batch->getBatchDataValue('averageFilesize'));
        self::assertSame(1000, $batch->getBatchDataValue('averageDuration'));
        // ...but its measurements are still recorded on the item.
        self::assertSame(0.0, $this->itemAt($batch, self::SHORT)->getItemDataValue('duration'));
        self::assertSame(9_999_999, $this->itemAt($batch, self::SHORT)->getItemDataValue('bitrate'));
    }

    public function testASeasonBelowTheMinimumSizeIsSkipped(): void
    {
        self::assertSame(3, FindAbnormalEpisodeDuration::DEFAULT_MIN_SEASON_SIZE);
        $batch = $this->runBatch([self::SHORT => 100.0, self::MID_A => 1750.0], ['min_season_size' => 3]);

        self::assertFalse($batch->shouldContinueBatch());
        foreach ($batch->getTaskRunFiles() as $item) {
            $outcome = $batch->getOutcome($item);
            self::assertNotNull($outcome);
            self::assertTrue($outcome->isSkipped());
            self::assertFalse($outcome->hasEffect());
            self::assertSame('The run selects 2 episodes of the season, fewer than the minimum of 3', $outcome->report?->summary);
        }
    }

    public function testASeasonAtTheMinimumSizeIsJudged(): void
    {
        $batch = $this->runBatch([self::SHORT => 100.0, self::MID_A => 1750.0, self::MID_B => 1750.0], ['min_season_size' => 3]);

        $this->assertMatched($batch, self::SHORT, true);
    }

    public function testTrimmingEveryDurationLeavesAZeroMean(): void
    {
        $batch = $this->runBatch([self::SHORT => 100.0, self::MID_A => 200.0], ['outlier_ratio' => 0.5]);

        self::assertSame(0, $batch->getBatchDataValue('averageDuration'));
    }

    public function testSymmetricDurationThresholdExcludesEqualityInBothDirections(): void
    {
        $batch = $this->runBatch([self::SHORT => 100.0, self::MID_A => 300.0], ['deviation_ratio' => 0.5, 'flag_longer_too' => true]);

        $this->assertMatched($batch, self::SHORT, false);
        $this->assertMatched($batch, self::MID_A, false);
    }

    public function testAnEmptySeasonStopsAtTheMinimumClamp(): void
    {
        $batch = $this->runBatch([], ['min_season_size' => 0]);

        self::assertFalse($batch->shouldContinueBatch());
        self::assertNull($batch->getBatchDataValue('averageDuration'));
    }


    /** @return iterable<string, array{list<float>, array<string, mixed>, int, bool, string}> */
    public static function comparisonReports(): iterable
    {
        yield 'short match' => [[600.0, 2700.0, 2700.0], ['deviation_ratio' => 0.2], 0, true, "Duration 10:00, 70% under the season's 33:20"];
        yield 'miss' => [[2400.0, 2700.0, 3000.0], ['deviation_ratio' => 0.2], 0, false, "Duration 40:00, within 20% of the season's 45:00"];
        yield 'long match' => [[1400.0, 1400.0, 3200.0], ['flag_longer_too' => true], 2, true, "Duration 53:20, 60% over the season's 33:20"];
        yield 'long disabled' => [[1400.0, 1400.0, 3200.0], [], 2, false, "Duration 53:20, above the season's 33:20"];
        // An episode a second longer than the average is within the limit, whatever the option says.
        yield 'slightly long disabled' => [[1250.0, 1250.0, 1251.0], [], 2, false, "Duration 20:51, within 50% of the season's 20:50"];
        yield 'missing duration' => [[0.0, 1000.0, 1000.0], [], 0, false, 'The file has no duration'];
        yield 'no reference' => [[100.0, 200.0], ['outlier_ratio' => 0.5], 0, false, 'No season average to compare with'];
        yield 'boundary' => [[600.0, 1800.0], ['deviation_ratio' => 0.5], 0, false, "Duration 10:00, within 50% of the season's 20:00"];
        yield 'trimmed reference' => [[100.0, 1000.0, 1100.0, 1200.0, 9000.0], ['outlier_ratio' => 0.3, 'deviation_ratio' => 0.2], 0, true, "Duration 1:40, 90.91% under the season's 18:20"];
    }

    /** @param list<float> $values
     * @param array<string, mixed> $options
     */
    #[DataProvider('comparisonReports')]
    public function testAMatchAndAMissNameTheComparison(array $values, array $options, int $index, bool $matched, string $summary): void
    {
        $paths = [self::SHORT, self::MID_A, self::MID_B, self::LONG_A, self::LONG_B];
        $durations = [];
        foreach ($values as $i => $value) {
            $durations[$paths[$i]] = $value;
        }
        $batch = $this->runBatch($durations, $options);
        $outcome = $batch->getOutcome($this->itemAt($batch, $paths[$index]));
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($matched, $outcome->matched);
        self::assertFalse($outcome->changed);
        self::assertFalse($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        self::assertSame([], $outcome->report->details);
    }

    public function testAnUnreadableFileCarriesTheMediaInfoCause(): void
    {
        $file = new TaskRunFile('/library/Show/Season 01/unreadable.mkv');
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::databaseFailure('Probe error at ' . $file->getRealPath()));
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));
        $options = new TaskRunOptions();
        $options->initialize(['min_season_size' => 1]);
        $task = new FindAbnormalEpisodeDuration($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $service, new ByteFormatter(), self::createStub(DisplayUtils::class), $this->silentPresenter(), $options);
        $batch = new BatchContext([$file]);
        $task->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Failed, $outcome->resolution);
        self::assertFalse($outcome->hasEffect());
        self::assertNotNull($outcome->report);
        self::assertSame('Could not read the MediaInfo', $outcome->report->summary);
        self::assertSame('output', $outcome->report->details[0]->kind);
        self::assertStringContainsString('Probe error at ' . $file->getRealPath(), $outcome->report->details[0]->text);
        $result = $task->processItem($file);
        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the MediaInfo', \App\Tasks\Batch\Results\FileReport::failure($result)->summary);
    }
}

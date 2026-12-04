<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Find\AbstractEpisodeMetricFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;

/** Checks thresholds, averages and independent size/bitrate matching for episode finders. */
abstract class AbstractEpisodeMetricFinderTest extends TestCase
{
    use ProvidesBatchLogPresenter;

    /** @return class-string<AbstractEpisodeMetricFinder> */
    abstract protected function finderClass(): string;

    /** @return 'filesize'|'bitrate' */
    abstract protected function metric(): string;

    /** @param array<string, int> $bitrateByPath maps a file path to its overall bitrate (bps) */
    private function mediainfoService(array $bitrateByPath): MediaInfoService
    {
        $metrics = [];
        foreach ($bitrateByPath as $path => $bitrate) {
            $metrics[$path] = ['bitrate' => 1_000_000, 'filesize' => 1_000_000, 'duration' => 3600.0];
            $metrics[$path][$this->metric()] = $bitrate;
        }

        return $this->mediainfoServiceForMetrics($metrics);
    }

    /**
 * The same stub with every measured field under the test's control, so the batch
 * averages can be asserted against numbers that are not all identical.
 *
 * @param array<string, array{bitrate: int, filesize: int, duration: float}> $metricsByPath
 * a path absent from the map gets a FAILING mediainfo lookup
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
 * @param array<string, array{bitrate: int, filesize: int, duration: float}> $metricsByPath
 * @param array<string, mixed> $options
 * @param list<string> $extraPaths items in the batch that mediainfo cannot answer for
 */
    private function runBatchWithMetrics(array $metricsByPath, array $options = [], array $extraPaths = []): BatchContext
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $masterOptions->method('isRemoveTempTracks')->willReturn(false);

        $runOptions = new TaskRunOptions();
        // The math is measured on seasons of any size, so the season minimum is off here.
        $runOptions->initialize($options + ['min_season_size' => 1]);

        $finderClass = $this->finderClass();
        $task = new $finderClass(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoServiceForMetrics($metricsByPath),
            new ByteFormatter(),
            self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(),
            $runOptions,
        );

        $paths = array_merge(array_keys($metricsByPath), $extraPaths);
        $items = array_map(static fn(string $p): TaskRunFile => new TaskRunFile($p), $paths);
        $batch = new BatchContext($items);
        $task->processBatch($batch);
        return $batch;
    }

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
 * @param array<string, int> $bitrateByPath
 * @param array<string, mixed> $options
 */
    private function runBatch(array $bitrateByPath, array $options = []): BatchContext
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $masterOptions->method('isRemoveTempTracks')->willReturn(false);

        $runOptions = new TaskRunOptions();
        // The math is measured on seasons of any size, so the season minimum is off here.
        $runOptions->initialize($options + ['min_season_size' => 1]);

        $finderClass = $this->finderClass();
        $task = new $finderClass(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoService($bitrateByPath),
            new ByteFormatter(),
            self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(),
            $runOptions,
        );

        $items = array_map(static fn(string $p): TaskRunFile => new TaskRunFile($p), array_keys($bitrateByPath));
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
        self::assertNotNull($target, "item $path must be in the batch");
        $outcome = $batch->getOutcome($target);
        self::assertInstanceOf(ProcessOutcome::class, $outcome, "item $path must have an outcome");
        self::assertSame($expected, $outcome->matched, "matched state for $path");
    }

    private const string LOW = '/library/Show/Season 01/Show S01E01 [x265].mkv';
    private const string MID = '/library/Show/Season 01/Show S01E03 [x265].mkv';
    private const string HIGH = '/library/Show/Season 01/Show S01E02 [x265].mkv';

    public function testDefaultRatioLeavesTheBoundaryEpisodeUnflagged(): void
    {
        // 2000 vs 6000 -> avg 4000; both episodes are exactly 2000 away, and half the
        // average is exactly 2000 -> strict `>` keeps them just inside.
        $batch = $this->runBatch([self::LOW => 2000, self::HIGH => 6000]);

        $this->assertMatched($batch, self::LOW, false);
        $this->assertMatched($batch, self::HIGH, false);
    }

    public function testTheLimitIsAShareOfTheAverageOnBothSides(): void
    {
        // At 0.4 the limit is 1600 for both episodes, each 2000 from the average of 4000.
        $batch = $this->runBatch([self::LOW => 2000, self::HIGH => 6000], ['deviation_ratio' => 0.4, 'flag_larger_too' => true]);

        $this->assertMatched($batch, self::LOW, true);
        $this->assertMatched($batch, self::HIGH, true);
    }

    public function testFlagLargerOffLeavesTheHighEpisodeOut(): void
    {
        $batch = $this->runBatch([self::LOW => 2000, self::HIGH => 6000], ['deviation_ratio' => 0.4, 'flag_larger_too' => false]);

        $this->assertMatched($batch, self::LOW, true);
        $this->assertMatched($batch, self::HIGH, false);
    }

    /** A value below the average differs by less than all of it, so 1.0 lists no low episode. */
    public function testARatioOfOneNeverFlagsALowEpisode(): void
    {
        $batch = $this->runBatch([self::LOW => 1, self::HIGH => 9000], ['deviation_ratio' => 1.0]);

        $this->assertMatched($batch, self::LOW, false);
    }

    /**
 * A fractional ratio that is not a whole number proves the option is read as a
 * float, not truncated to an int (int(0.9) would be 0 and flag everything).
 */
    public function testRaisingTheRatioSuppressesAnOtherwiseFlaggedEpisode(): void
    {
        // Widen the pair so the low episode is well outside at 0.7 but pulled back
        // inside once the ratio climbs past its deviation share.
        $flaggedAtDefault = $this->runBatch([self::LOW => 1000, self::HIGH => 9000], ['deviation_ratio' => 0.7]);
        $this->assertMatched($flaggedAtDefault, self::LOW, true);

        $suppressed = $this->runBatch([self::LOW => 1000, self::HIGH => 9000], ['deviation_ratio' => 5.0]);
        $this->assertMatched($suppressed, self::LOW, false);
    }

    public function testEveryMeasuredFieldIsRecordedOnTheItemItCameFrom(): void
    {
        $batch = $this->runBatchWithMetrics([
            self::LOW  => ['bitrate' => 2000, 'filesize' => 700_000, 'duration' => 1500.5],
            self::HIGH => ['bitrate' => 6000, 'filesize' => 2_100_000, 'duration' => 2700.5],
        ]);

        $low = $this->itemAt($batch, self::LOW);
        self::assertSame(2000, $low->getItemDataValue('bitrate'));
        self::assertSame(700_000, $low->getItemDataValue('filesize'));
        self::assertSame(1500.5, $low->getItemDataValue('duration'));

        $high = $this->itemAt($batch, self::HIGH);
        self::assertSame(6000, $high->getItemDataValue('bitrate'));
        self::assertSame(2_100_000, $high->getItemDataValue('filesize'));
        self::assertSame(2700.5, $high->getItemDataValue('duration'));
    }

    /**
 * The season averages are a proper mean. Sum over count. And the two integer ones
 * are rounded, not truncated. `round()` is the difference between 2001 and 2000 for a
 * season whose bitrates do not divide evenly, which is most of them.
 */
    public function testTheSeasonAveragesAreARoundedMeanOverEveryMeasuredEpisode(): void
    {
        // 1000 + 2000 + 3002 = 6002 / 3 = 2000.67 to 2001 (floor would say 2000).
        $batch = $this->runBatchWithMetrics([
            self::LOW  => ['bitrate' => 1000, 'filesize' => 1_000_000, 'duration' => 1000.0],
            self::MID  => ['bitrate' => 2000, 'filesize' => 2_000_000, 'duration' => 2000.0],
            self::HIGH => ['bitrate' => 3002, 'filesize' => 3_000_002, 'duration' => 3000.0],
        ]);

        self::assertSame(2001, $batch->getBatchDataValue('averageBitrate'), 'rounded up from 2000.67');
        self::assertSame(2_000_001, $batch->getBatchDataValue('averageFilesize'), 'rounded up from 2000000.67');
        self::assertSame(2000.0, $batch->getBatchDataValue('averageDuration'), 'the duration mean is not rounded');
    }

    public function testTheSeasonAveragesRoundDownBelowTheHalfway(): void
    {
        // 1000 + 2000 + 3001 = 6001 / 3 = 2000.33 to 2000 (ceil would say 2001).
        $batch = $this->runBatchWithMetrics([
            self::LOW  => ['bitrate' => 1000, 'filesize' => 1_000_000, 'duration' => 1000.0],
            self::MID  => ['bitrate' => 2000, 'filesize' => 2_000_000, 'duration' => 2000.0],
            self::HIGH => ['bitrate' => 3001, 'filesize' => 3_000_001, 'duration' => 3000.5],
        ]);

        self::assertSame(2000, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(2_000_000, $batch->getBatchDataValue('averageFilesize'));
        self::assertSame(2000.1666666666667, $batch->getBatchDataValue('averageDuration'));
    }

    /**
 * An episode mediainfo cannot answer for is left out of the mean entirely. It must not
 * count as a zero, which would drag every season average toward nothing.
 */
    public function testAnUnreadableEpisodeIsExcludedFromTheMeanRatherThanCountedAsZero(): void
    {
        $batch = $this->runBatchWithMetrics(
            [
                self::LOW  => ['bitrate' => 1000, 'filesize' => 1_000_000, 'duration' => 1000.0],
                self::HIGH => ['bitrate' => 3000, 'filesize' => 3_000_000, 'duration' => 3000.0],
            ],
            [],
            [self::MID],
        );

        self::assertSame(2000, $batch->getBatchDataValue('averageBitrate'), 'the mean is over the TWO readable episodes');
        self::assertSame(2_000_000, $batch->getBatchDataValue('averageFilesize'));
        self::assertSame(2000.0, $batch->getBatchDataValue('averageDuration'));
        self::assertNull($this->itemAt($batch, self::MID)->getItemDataValue('bitrate'), 'nothing is recorded for it');
    }

    /**
 * A season where nothing could be read has no mean at all. The averages stay zero
 * rather than dividing by a count of zero.
 */
    public function testASeasonWithNoReadableEpisodeKeepsZeroAverages(): void
    {
        $batch = $this->runBatchWithMetrics([], [], [self::LOW, self::HIGH]);

        self::assertSame(0, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(0, $batch->getBatchDataValue('averageFilesize'));
        self::assertSame(0, $batch->getBatchDataValue('averageDuration'));
    }

    private const string LOW_B = '/library/Show/Season 01/Show S01E04 [x265].mkv';

    public function testALargerEpisodeIsLeftOutByDefault(): void
    {
        // 1000/1000/9000 averages 3667, and only the low episodes are 2667 under it.
        $batch = $this->runBatch([self::LOW => 1000, self::LOW_B => 1000, self::HIGH => 9000], ['deviation_ratio' => 0.5]);

        $this->assertMatched($batch, self::HIGH, false);
        $this->assertMatched($batch, self::LOW, true);
    }

    public function testTurningOnLargerEpisodesFlagsTheHighEpisodeToo(): void
    {
        // At 0.5 the high episode's threshold is 1833 against a deviation of 5333.
        $batch = $this->runBatch(
            [self::LOW => 1000, self::LOW_B => 1000, self::HIGH => 9000],
            ['deviation_ratio' => 0.5, 'flag_larger_too' => true],
        );

        $this->assertMatched($batch, self::HIGH, true);
        $this->assertMatched($batch, self::LOW, true);
    }

    public function testTurningOffLargerEpisodesFlagsLowerMeasurementsOnly(): void
    {
        $batch = $this->runBatch(
            [self::LOW => 1000, self::LOW_B => 1000, self::HIGH => 9000],
            ['deviation_ratio' => 0.5, 'flag_larger_too' => false],
        );

        $this->assertMatched($batch, self::HIGH, false);
        $this->assertMatched($batch, self::LOW, true);
    }

    public function testASeasonBelowTheMinimumSizeIsSkipped(): void
    {
        self::assertSame(3, AbstractEpisodeMetricFinder::DEFAULT_MIN_SEASON_SIZE);
        $batch = $this->runBatch([self::LOW => 1000, self::HIGH => 9000], ['deviation_ratio' => 0.9, 'min_season_size' => 3]);

        self::assertFalse($batch->shouldContinueBatch());
        foreach ($batch->getTaskRunFiles() as $item) {
            $outcome = $batch->getOutcome($item);
            self::assertNotNull($outcome);
            self::assertTrue($outcome->isSkipped());
            self::assertFalse($outcome->hasEffect());
            self::assertSame('The run selects 2 episodes of the season, fewer than the minimum of 3', $outcome->report?->summary);
        }
    }
    public function testMatchingUsesOnlyTheTasksOwnMeasurement(): void
    {
        $own = $this->metric();
        $other = $own === 'filesize' ? 'bitrate' : 'filesize';
        $metrics = [];
        foreach ([self::LOW => 1000, self::MID => 1000, self::HIGH => 9000] as $path => $value) {
            $metrics[$path] = $this->comparisonMeasurements($value, 3000);
        }
        $batch = $this->runBatchWithMetrics($metrics, ['deviation_ratio' => 0.5, 'flag_larger_too' => true]);
        $this->assertMatched($batch, self::HIGH, true);

        foreach ($metrics as &$measurement) {
            $measurement[$other] = $measurement[$own];
            $measurement[$own] = 3000;
        }
        unset($measurement);
        $batch = $this->runBatchWithMetrics($metrics, ['deviation_ratio' => 0.5, 'flag_larger_too' => true]);
        foreach (array_keys($metrics) as $path) {
            $this->assertMatched($batch, $path, false);
        }
    }

    public function testMissingMeasurementsAreExcludedFromTheMean(): void
    {
        $own = $this->metric();
        $batch = $this->runBatchWithMetrics([
            self::LOW => $this->comparisonMeasurements(1000, 3000),
            self::MID => $this->comparisonMeasurements(0, 3000),
            self::HIGH => $this->comparisonMeasurements(3000, 3000),
        ]);
        $averageKey = $own === 'filesize' ? 'averageFilesize' : 'averageBitrate';
        self::assertSame(2000, $batch->getBatchDataValue($averageKey));
        self::assertNull($this->itemAt($batch, self::MID)->getItemDataValue($own));
        $this->assertMatched($batch, self::MID, false);
    }

    /** @return array{bitrate: int, filesize: int, duration: float} */
    private function comparisonMeasurements(int $value, int $other): array
    {
        return [
            'bitrate' => $this->metric() === 'bitrate' ? $value : $other,
            'filesize' => $this->metric() === 'filesize' ? $value : $other,
            'duration' => 3600.0,
        ];
    }


    public function testTheOneSidedThresholdExcludesAnExactDeviation(): void
    {
        $batch = $this->runBatch([self::LOW => 2000, self::HIGH => 6000], ['flag_larger_too' => false]);

        $this->assertMatched($batch, self::LOW, false);
        $this->assertMatched($batch, self::HIGH, false);
    }

    public function testASeasonAtTheMinimumSizeIsEvaluated(): void
    {
        $batch = $this->runBatch(
            [self::LOW => 1000, self::MID => 1000, self::HIGH => 9000],
            ['min_season_size' => 3, 'deviation_ratio' => 0.5, 'flag_larger_too' => true],
        );

        self::assertTrue($batch->shouldContinueBatch());
        $this->assertMatched($batch, self::HIGH, true);
    }

    public function testANonpositiveMinimumStillEvaluatesASingleEpisode(): void
    {
        $batch = $this->runBatch([self::LOW => 1000], ['min_season_size' => 0]);

        self::assertTrue($batch->shouldContinueBatch());
        $this->assertMatched($batch, self::LOW, false);
    }

    public function testAnEmptySeasonStopsAtTheMinimumClamp(): void
    {
        $batch = $this->runBatch([], ['min_season_size' => 0]);

        self::assertFalse($batch->shouldContinueBatch());
        self::assertNull($batch->getBatchDataValue('averageBitrate'));
    }

    public function testAnUndersizedSeasonDoesNotReadMetadata(): void
    {
        $service = $this->createMock(MediaInfoService::class);
        $service->expects(self::never())->method('getMediaInfoWithInMemoryFallback');
        $options = new TaskRunOptions();
        $options->initialize(['min_season_size' => 3]);
        $finderClass = $this->finderClass();
        $task = new $finderClass(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $service,
            new ByteFormatter(),
            self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(),
            $options,
        );
        $batch = new BatchContext([new TaskRunFile(self::LOW)]);

        $task->processBatch($batch);

        self::assertFalse($batch->shouldContinueBatch());
    }

    public function testAnUnreadableFirstEpisodeDoesNotPreventLaterMeasurements(): void
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnOnConsecutiveCalls(
            Result::databaseFailure('unreadable first episode'),
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(overallBitRate: 321, fileSize: 987, duration: 654.5))),
        );
        $options = new TaskRunOptions();
        $options->initialize(['min_season_size' => 1]);
        $finderClass = $this->finderClass();
        $task = new $finderClass(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $service,
            new ByteFormatter(),
            self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(),
            $options,
        );
        $batch = new BatchContext([new TaskRunFile(self::LOW), new TaskRunFile(self::HIGH)]);

        $task->processBatch($batch);

        self::assertSame(321, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(987, $batch->getBatchDataValue('averageFilesize'));
        self::assertSame(654.5, $batch->getBatchDataValue('averageDuration'));
    }

    public function testSparseMetadataRetainsZeroDefaultsForTheOtherMeasurements(): void
    {
        $general = $this->metric() === 'bitrate'
            ? new MediaInfoGeneral(overallBitRate: 123)
            : new MediaInfoGeneral(fileSize: 456);
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(general: $general)));
        $options = new TaskRunOptions();
        $options->initialize(['min_season_size' => 1]);
        $finderClass = $this->finderClass();
        $task = new $finderClass(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $service,
            new ByteFormatter(),
            self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(),
            $options,
        );
        $item = new TaskRunFile(self::LOW);
        $batch = new BatchContext([$item]);

        $task->processBatch($batch);

        self::assertSame($this->metric() === 'bitrate' ? 123 : 0, $item->getItemDataValue('bitrate'));
        self::assertSame($this->metric() === 'filesize' ? 456 : 0, $item->getItemDataValue('filesize'));
        self::assertSame(0.0, $item->getItemDataValue('duration'));
        self::assertSame(0.0, $batch->getBatchDataValue('averageDuration'));
    }


    /** @return iterable<string, array{list<int>, array<string, mixed>, int, bool, string, string}> */
    public static function comparisonReports(): iterable
    {
        yield 'low match' => [[2_000_000, 6_000_000], ['deviation_ratio' => 0.4], 0, true,
            "Bitrate 2 Mb/s, 50% under the season's 4 Mb/s", "Size 1.91 MB, 50% under the season's 3.81 MB"];
        yield 'high miss' => [[2_000_000, 6_000_000], ['deviation_ratio' => 0.6, 'flag_larger_too' => true], 1, false,
            "Bitrate 6 Mb/s, within 60% of the season's 4 Mb/s", "Size 5.72 MB, within 60% of the season's 3.81 MB"];
        yield 'exact boundary' => [[2_000_000, 6_000_000], ['deviation_ratio' => 0.5], 0, false,
            "Bitrate 2 Mb/s, within 50% of the season's 4 Mb/s", "Size 1.91 MB, within 50% of the season's 3.81 MB"];
        yield 'high match' => [[2_000_000, 2_000_000, 8_000_000], ['deviation_ratio' => 0.4, 'flag_larger_too' => true], 2, true,
            "Bitrate 8 Mb/s, 100% over the season's 4 Mb/s", "Size 7.63 MB, 100% over the season's 3.81 MB"];
        yield 'higher disabled' => [[2_000_000, 2_000_000, 8_000_000], ['deviation_ratio' => 0.4, 'flag_larger_too' => false], 2, false,
            "Bitrate 8 Mb/s, above the season's 4 Mb/s", "Size 7.63 MB, above the season's 3.81 MB"];
        // An episode a little above the average is within the limit, whatever the option says.
        yield 'slightly higher disabled' => [[4_000_000, 4_000_000, 4_400_000], ['deviation_ratio' => 0.5, 'flag_larger_too' => false], 2, false,
            "Bitrate 4.4 Mb/s, within 50% of the season's 4.13 Mb/s", "Size 4.20 MB, within 50% of the season's 3.94 MB"];
        yield 'missing measurement' => [[0, 6_000_000], [], 0, false,
            'The file has no bitrate', 'The file has no size'];
    }

    /** @param list<int> $values
     * @param array<string, mixed> $options
     */
    #[DataProvider('comparisonReports')]
    public function testAMatchAndAMissNameTheComparison(array $values, array $options, int $index, bool $matched, string $bitrateSummary, string $sizeSummary): void
    {
        $paths = [self::LOW, self::HIGH, self::MID];
        $metrics = [];
        foreach ($values as $i => $value) {
            $metrics[$paths[$i]] = $this->comparisonMeasurements($value, 3_000_000);
        }
        $batch = $this->runBatchWithMetrics($metrics, $options);
        $outcome = $batch->getOutcome($this->itemAt($batch, $paths[$index]));
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($matched, $outcome->matched);
        self::assertFalse($outcome->changed);
        self::assertFalse($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        self::assertSame($this->metric() === 'bitrate' ? $bitrateSummary : $sizeSummary, $outcome->report->summary);
        foreach ($outcome->report->details as $detail) {
            self::assertSame('text', $detail->kind);
        }
    }

    public function testTheTaskLeavesOutSpecialsAsTheSimilarFindersDo(): void
    {
        $attributes = (new \ReflectionClass($this->finderClass()))->getAttributes(\App\Tasks\Contracts\Task::class);

        self::assertCount(1, $attributes);
        self::assertSame(\App\Tasks\User\Find\SpecialsPathFilter::EXCLUDE_PATHS, $attributes[0]->newInstance()->defaults['exclude_paths']);
    }

    public function testAnUnreadableEpisodeCarriesTheMediaInfoCause(): void
    {
        $batch = $this->runBatchWithMetrics([self::LOW => $this->comparisonMeasurements(3_000_000, 3_000_000)], [], [self::MID]);
        $outcome = $batch->getOutcome($this->itemAt($batch, self::MID));
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Failed, $outcome->resolution);
        self::assertFalse($outcome->hasEffect());
        self::assertNotNull($outcome->report);
        self::assertSame('Could not read the MediaInfo', $outcome->report->summary);
        self::assertSame('output', $outcome->report->details[0]->kind);
        self::assertStringContainsString('no mediainfo for ' . self::MID, $outcome->report->details[0]->text);
    }

    public function testASecondSeasonUsesItsOwnAverage(): void
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));
        $options = new TaskRunOptions();
        $options->initialize(['min_season_size' => 1, 'deviation_ratio' => 0.4]);
        $class = $this->finderClass();
        $task = new $class(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoService([self::LOW => 2_000_000, self::HIGH => 6_000_000, self::MID => 12_000_000]),
            new ByteFormatter(),
            self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(),
            $options,
        );
        $first = new BatchContext([new TaskRunFile(self::LOW), new TaskRunFile(self::HIGH)]);
        $second = new BatchContext([new TaskRunFile(self::MID)]);
        $task->processBatch($first);
        $task->processBatch($second);

        $firstReport = $first->getOutcome($this->itemAt($first, self::LOW))?->report;
        self::assertSame($this->metric() === 'bitrate' ? "Bitrate 2 Mb/s, 50% under the season's 4 Mb/s" : "Size 1.91 MB, 50% under the season's 3.81 MB", $firstReport?->summary);
        $outcome = $second->getOutcome($this->itemAt($second, self::MID));
        self::assertNotNull($outcome);
        self::assertFalse($outcome->hasEffect());
        self::assertSame($this->metric() === 'bitrate' ? "Bitrate 12 Mb/s, within 40% of the season's 12 Mb/s" : "Size 11.44 MB, within 40% of the season's 11.44 MB", $outcome->report?->summary);
    }
}

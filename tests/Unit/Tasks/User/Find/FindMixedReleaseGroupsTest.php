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
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Release\ReleaseFactsParser;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\ReportUnitTracker;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseNames;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Find\EpisodeLabelResolver;
use App\Tasks\User\Find\FindMixedReleaseGroups;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;

/** Mixed seasons match differing files and retain their comparison reports. */
final class FindMixedReleaseGroupsTest extends TestCase
{
    use BuildsTaskFacts;
    use \Tests\Support\Tasks\SeasonFinderCharacterization;

    #[DataProvider('seasonCases')]
    public function testSeasonOutputsStayTheSame(string $case): void
    {
        $this->assertSeasonCharacterization(FindMixedReleaseGroups::class, $case);
    }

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

    /** @param array<string, mixed> $options */
    private static function runOptionsWith(array $options): TaskRunOptions
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        return $runOptions;
    }

    /**
     * @param list<string> $paths
     * @param array<string, mixed> $options
     */
    private function runBatch(array $paths, array $options = [], ?ReportUnitTracker $units = null): BatchContext
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $masterOptions->method('isRemoveTempTracks')->willReturn(false);

        $task = new FindMixedReleaseGroups(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new ReleaseNames(new ReleaseFactsParser()),
            new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: self::createStub(MediaIdentityRepository::class))),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            self::runOptionsWith($options),
        );

        $items = array_map(static fn(string $p): TaskRunFile => new TaskRunFile($p), $paths);
        $batch = new BatchContext($items);
        if ($units !== null) {
            $batch->setUnitTracker($units);
        }
        $task->processBatch($batch);
        return $batch;
    }

    /**
     * The season's row reads the season: a uniform season names its one group once, in its
     * summary, and a season whose first file Ignore Unknown Release Groups leaves out reads as
     * the season of its named files, never as that file.
     */
    public function testASeasonsRowReadsTheSeasonRatherThanItsFirstFile(): void
    {
        $uniform = ['/library/Show/Season 01/Show S01E01 1080p -SPARKS.mkv', '/library/Show/Season 01/Show S01E02 1080p -SPARKS.mkv'];
        $reports = self::seasonReports($uniform, []);
        self::assertSame(["The season's episodes are all from SPARKS"], array_map(static fn(FileReport $r): string => $r->summary, $reports));
        self::assertSame([], $reports[0]->details, 'the summary names the group, so the row repeats it nowhere');

        $unnamedFirst = ['/library/Show/Season 01/Show.S01E01.1080p.mkv', '/library/Show/Season 01/Show S01E02 1080p -SPARKS.mkv', '/library/Show/Season 01/Show S01E03 1080p -SPARKS.mkv'];
        $reports = self::seasonReports($unnamedFirst, ['ignore_unknown' => true]);
        self::assertSame(["The season's known release groups are all SPARKS"], array_map(static fn(FileReport $r): string => $r->summary, $reports));
    }

    /**
     * The reports the task gives the season's row, in order, for one season batch.
     *
     * @param list<string> $paths
     * @param array<string, mixed> $options
     * @return list<FileReport>
     */
    private function seasonReports(array $paths, array $options): array
    {
        $units = new class (array_fill_keys($paths, 1), [1 => '/library/Show|Season 01'], 0) extends ReportUnitTracker {
            /** @var list<FileReport> */
            public array $given = [];

            #[\Override]
            public function report(string $path, FileReport $report): void
            {
                $this->given[] = $report;
            }
        };
        $this->runBatch($paths, $options, $units);

        return $units->given;
    }

    public function testUniformReleaseGroupIsNotReported(): void
    {
        $batch = $this->runBatch([
            '/library/Show/Season 01/Show S01E01 1080p -SPARKS.mkv',
            '/library/Show/Season 01/Show S01E02 1080p -SPARKS.mkv',
        ]);

        self::assertFalse($batch->shouldContinueBatch(), 'one release group must stop the batch');
        foreach ($batch->getTaskRunFiles() as $item) {
            self::assertSame(ItemResolution::Evaluated, $batch->getOutcome($item)?->resolution);
            self::assertFalse($batch->getOutcome($item)->matched);
            self::assertSame("The season's episodes are all from SPARKS", $batch->getOutcome($item)->report?->summary);
        }
    }

    public function testMixedReleaseGroupsFlagEveryMember(): void
    {
        $batch = $this->runBatch([
            '/library/Show/Season 01/Show S01E01 1080p -SPARKS.mkv',
            '/library/Show/Season 01/Show S01E02 1080p -NTb.mkv',
        ]);

        self::assertTrue($batch->shouldContinueBatch(), 'two release groups must keep the batch going');
        foreach ($batch->getTaskRunFiles() as $item) {
            $outcome = $batch->getOutcome($item);
            self::assertNotNull($outcome);
            self::assertTrue($outcome->matched, 'every member of a mixed season is a match');
        }
    }

    /**
 * A missing release group is the sentinel 'NULL'; paired with a real group that
 * is two distinct values, so the mix is flagged. Proves null is treated as its
 * own group rather than folded away.
 */
    public function testMissingReleaseGroupCountsAsDistinct(): void
    {
        $batch = $this->runBatch([
            '/library/Show/Season 01/Show S01E01 1080p -SPARKS.mkv',
            '/library/Show/Season 01/Show.S01E02.1080p.mkv',
        ]);

        self::assertTrue($batch->shouldContinueBatch(), 'a named group plus an unnamed one is a mix');
    }

    public function testSingleEpisodeSeasonIsNeverReported(): void
    {
        $batch = $this->runBatch([
            '/library/Show/Season 01/Show S01E01 1080p -SPARKS.mkv',
        ]);

        self::assertFalse($batch->shouldContinueBatch(), 'a lone episode cannot be a mix');
    }

    public function testIgnoringUnknownGroupsLeavesANamedAndAnUnnamedPairAlone(): void
    {
        $batch = $this->runBatch([
            '/library/Show/Season 01/Show S01E01 1080p -SPARKS.mkv',
            '/library/Show/Season 01/Show.S01E02.1080p.mkv',
        ], ['ignore_unknown' => true]);

        self::assertFalse($batch->shouldContinueBatch(), 'one named group and an unparseable name is not a mix');
    }

    public function testIgnoringUnknownGroupsStillFlagsTwoNamedGroups(): void
    {
        $batch = $this->runBatch([
            '/library/Show/Season 01/Show S01E01 1080p -SPARKS.mkv',
            '/library/Show/Season 01/Show S01E02 1080p -NTb.mkv',
            '/library/Show/Season 01/Show.S01E03.1080p.mkv',
        ], ['ignore_unknown' => true]);

        self::assertTrue($batch->shouldContinueBatch());
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, bool, bool, string, list<string>, list<list<string>>}> */
    public static function comparisonReports(): iterable
    {

        yield 'match' => [['Show S01E01 1080p -NTb.mkv', 'Show S01E02 1080p -SPARKS.mkv'], [], true, false, 'Release group NTb, one of 2 release groups in the season', ['Release group', 'Season release groups'], [['NTb'], ['NTb', 'SPARKS']]];
        yield 'uniform' => [['Show S01E01 1080p -NTb.mkv', 'Show S01E02 1080p -NTb.mkv'], [], false, false, "The season's episodes are all from NTb", ['Release group', 'Season release groups'], [['NTb'], ['NTb']]];
        yield 'single' => [['Show S01E01 1080p -NTb.mkv'], [], false, false, "The season's episodes are all from NTb", ['Release group', 'Season release groups'], [['NTb'], ['NTb']]];
        yield 'unknown' => [['Show.S01E01.mkv', 'Show S01E02 1080p -NTb.mkv'], [], true, false, 'Release group Unknown, one of 2 release groups in the season', ['Release group', 'Season release groups'], [['Unknown'], ['Unknown', 'NTb']]];
        yield 'ignored unknown' => [['Show.S01E01.mkv', 'Show S01E02 1080p -NTb.mkv'], ['ignore_unknown' => true], false, true, NameMark::fromStars('No release group in the filename, so *Ignore Unknown Release Groups* leaves the file out of the comparison'), [], []];
        yield 'all unknown' => [['Show.S01E01.mkv'], [], false, false, "The season's episodes have no release group in their filenames", ['Release group', 'Season release groups'], [['Unknown'], ['Unknown']]];
        yield 'all unknown with unknown ignored' => [['Show.S01E01.mkv', 'Show.S01E02.mkv'], ['ignore_unknown' => true], false, false, "The season's episodes have no release group in their filenames", ['Release group', 'Season release groups'], [['Unknown'], ['Unknown']]];
        yield 'uniform with unknown ignored and none unknown' => [['Show S01E01 1080p -NTb.mkv', 'Show S01E02 1080p -NTb.mkv'], ['ignore_unknown' => true], false, false, "The season's episodes are all from NTb", ['Release group', 'Season release groups'], [['NTb'], ['NTb']]];
        yield 'known with unknown ignored' => [['Show S01E01 1080p -NTb.mkv', 'Show.S01E02.mkv'], ['ignore_unknown' => true], false, false, "The season's known release groups are all NTb", ['Release group', 'Season release groups'], [['NTb'], ['NTb']]];
        yield 'mixed with unknown ignored' => [['Show.S01E01.mkv', 'Show S01E02 1080p -NTb.mkv', 'Show S01E03 1080p -SPARKS.mkv'], ['ignore_unknown' => true], false, true, NameMark::fromStars('No release group in the filename, so *Ignore Unknown Release Groups* leaves the file out of the comparison'), [], []];

    }

    /** @param list<string> $names
     * @param array<string, mixed> $options
     * @param list<string> $labels
     * @param list<list<string>> $tags
     */
    #[DataProvider('comparisonReports')]
    public function testAMatchAndAMissNameTheComparison(array $names, array $options, bool $matched, bool $skipped, string $summary, array $labels, array $tags): void
    {
        $paths = array_map(static fn(string $name): string => '/library/Show/Season 01/' . $name, $names);
        $batch = $this->runBatch($paths, $options);
        $outcome = $batch->getOutcome($batch->getTaskRunFiles()[0]);
        self::assertNotNull($outcome);
        self::assertSame($skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($matched, $outcome->matched);
        self::assertFalse($outcome->changed);
        self::assertFalse($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        self::assertSame($labels, array_column($outcome->report->details, 'label'));
        foreach ($outcome->report->details as $index => $detail) {
            self::assertSame('tags', $detail->kind);
            self::assertSame($index === 0 && $matched ? FileReportTagTone::Found : FileReportTagTone::Fact, $detail->tone);
            self::assertSame($tags[$index], array_column($detail->items, 'text'));
        }
        foreach ($batch->getTaskRunFiles() as $file) {
            self::assertNotNull($batch->getOutcome($file)?->report);
        }
    }
}

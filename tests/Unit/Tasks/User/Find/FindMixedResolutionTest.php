<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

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
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseNames;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Find\EpisodeLabelResolver;
use App\Tasks\User\Find\FindMixedResolution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;

/** Mixed seasons match differing files and retain their comparison reports. */
final class FindMixedResolutionTest extends TestCase
{
    use BuildsTaskFacts;
    use \Tests\Support\Tasks\SeasonFinderCharacterization;

    #[DataProvider('seasonCases')]
    public function testSeasonOutputsStayTheSame(string $case): void
    {
        $this->assertSeasonCharacterization(FindMixedResolution::class, $case);
    }

    /** BatchLogPresenter and Logger are both final, so this is real and silent. */
    private function silentPresenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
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

    /** @param array<string, mixed> $options */
    private function task(array $options = []): FindMixedResolution
    {
        return new FindMixedResolution(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new ReleaseNames(new ReleaseFactsParser()),
            new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: self::createStub(MediaIdentityRepository::class))),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            self::runOptionsWith($options),
        );
    }

    /** @param list<string> $paths */
    private function batchOf(array $paths): BatchContext
    {
        $items = array_map(static fn(string $p): TaskRunFile => new TaskRunFile($p), $paths);
        return new BatchContext($items);
    }

    public function testUniformSeasonIsNotFlaggedAndEachMemberIsANoOp(): void
    {
        $task = $this->task();
        $batch = $this->batchOf([
            '/library/Show/Season 01/Show S01E01 1080p -GRP.mkv',
            '/library/Show/Season 01/Show S01E02 1080p -GRP.mkv',
        ]);

        $task->beforeBatch($batch);

        self::assertFalse($batch->shouldContinueBatch(), 'one distinct resolution must stop the batch');
        foreach ($batch->getTaskRunFiles() as $item) {
            $result = $task->processItem($item);
            self::assertTrue($result->isSuccess());
            self::assertFalse($result->getValue()->hasEffect());
            self::assertSame("The season's episodes are all 1080p", $result->getValue()->report?->summary);
        }
    }

    public function testMixedSeasonIsFlaggedAndEveryMemberMatches(): void
    {
        $task = $this->task();
        $batch = $this->batchOf([
            '/library/Show/Season 01/Show S01E01 1080p -GRP.mkv',
            '/library/Show/Season 01/Show S01E02 720p -GRP.mkv',
        ]);

        $task->processBatch($batch);

        self::assertTrue($batch->shouldContinueBatch(), 'two distinct resolutions must keep the batch going');
        foreach ($batch->getTaskRunFiles() as $item) {
            self::assertTrue($batch->getOutcome($item)?->matched);
        }
    }

    /**
 * A file whose resolution the parser cannot read becomes the sentinel 'unknown';
 * paired with a real resolution that is still two distinct values, so the group
 * is flagged. Proves the map keys on the parsed value, not on a match/no-match.
 */
    public function testUnparseableResolutionCountsAsADistinctValue(): void
    {
        $task = $this->task();
        $batch = $this->batchOf([
            '/library/Show/Season 01/Show S01E01 1080p -GRP.mkv',
            '/library/Show/Season 01/Show S01E02 -GRP.mkv',
        ]);

        $task->beforeBatch($batch);

        self::assertTrue($batch->shouldContinueBatch(), 'known + unknown is still a mix');
    }

    public function testIgnoringUnknownResolutionsLeavesAKnownAndAnUnknownPairAlone(): void
    {
        $task = $this->task(['ignore_unknown' => true]);
        $batch = $this->batchOf([
            '/library/Show/Season 01/Show S01E01 1080p -GRP.mkv',
            '/library/Show/Season 01/Show S01E02 -GRP.mkv',
        ]);

        $task->beforeBatch($batch);

        self::assertFalse($batch->shouldContinueBatch());
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, bool, bool, string, list<string>, list<list<string>>}> */
    public static function comparisonReports(): iterable
    {

        yield 'match' => [['Show S01E01 720p -NTb.mkv', 'Show S01E02 1080p -NTb.mkv'], [], true, false, '720p, one of 2 resolutions in the season', ['Resolution', 'Season resolutions'], [['720p'], ['720p', '1080p']]];
        yield 'uniform' => [['Show S01E01 1080p -NTb.mkv', 'Show S01E02 1080p -NTb.mkv'], [], false, false, "The season's episodes are all 1080p", ['Resolution', 'Season resolutions'], [['1080p'], ['1080p']]];
        yield 'unknown' => [['Show.S01E01.mkv', 'Show.S01E02.1080p.mkv'], [], true, false, 'Unknown, one of 2 resolutions in the season', ['Resolution', 'Season resolutions'], [['Unknown'], ['Unknown', '1080p']]];
        yield 'ignored unknown' => [['Show.S01E01.mkv', 'Show.S01E02.1080p.mkv'], ['ignore_unknown' => true], false, true, NameMark::fromStars('No resolution in the filename, so *Ignore Unknown Resolutions* leaves the file out of the comparison'), [], []];
        yield 'all unknown' => [['Show.S01E01.mkv'], [], false, false, "The season's episodes have no resolution in their filenames", ['Resolution', 'Season resolutions'], [['Unknown'], ['Unknown']]];
        yield 'all unknown with unknown ignored' => [['Show.S01E01.mkv', 'Show.S01E02.mkv'], ['ignore_unknown' => true], false, false, "The season's episodes have no resolution in their filenames", ['Resolution', 'Season resolutions'], [['Unknown'], ['Unknown']]];
        yield 'uniform with unknown ignored and none unknown' => [['Show S01E01 1080p -NTb.mkv', 'Show S01E02 1080p -NTb.mkv'], ['ignore_unknown' => true], false, false, "The season's episodes are all 1080p", ['Resolution', 'Season resolutions'], [['1080p'], ['1080p']]];
        yield 'known with unknown ignored' => [['Show.S01E01.1080p.mkv', 'Show.S01E02.mkv'], ['ignore_unknown' => true], false, false, "The season's known resolutions are all 1080p", ['Resolution', 'Season resolutions'], [['1080p'], ['1080p']]];
        yield 'mixed with unknown ignored' => [['Show.S01E01.mkv', 'Show.S01E02.1080p.mkv', 'Show.S01E03.720p.mkv'], ['ignore_unknown' => true], false, true, NameMark::fromStars('No resolution in the filename, so *Ignore Unknown Resolutions* leaves the file out of the comparison'), [], []];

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
        $task = $this->task($options);
        $batch = $this->batchOf($paths);
        $task->processBatch($batch);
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

    /** @return iterable<string, array{list<string>, array<string, mixed>, list<string>, list<string>}> */
    public static function nameForms(): iterable
    {
        yield 'a DVD episode among 1080p' => [['S01E01 [WEBDL-1080p]-GRP.mkv', 'S01E02 [WEBDL-1080p]-GRP.mkv', 'S01E03 [DVD]-GRP.mkv'], [], ['1080p', '1080p', '480p'], ['majority', 'majority', 'matched']];
        yield 'an SDTV episode among 1080p, unknown ignored' => [['S01E01 [WEBDL-1080p]-GRP.mkv', 'S01E02 [WEBDL-1080p]-GRP.mkv', 'S01E03 [SDTV]-GRP.mkv'], ['ignore_unknown' => true], ['1080p', '1080p', '480p'], ['majority', 'majority', 'matched']];
        yield 'DVD and SDTV share 480p' => [['S01E01 [DVD]-GRP.mkv', 'S01E02 [SDTV]-GRP.mkv'], [], ['480p', '480p'], ['uniform', 'uniform']];
        yield '4K and UHD read as 2160p' => [['S01E01.2160p.WEB-DL-GRP.mkv', 'S01E02.4K.WEB-DL-GRP.mkv', 'S01E03.UHD.BluRay-GRP.mkv'], [], ['2160p', '2160p', '2160p'], ['uniform', 'uniform', 'uniform']];
        yield 'an unnamed file, unknown ignored' => [['S01E01.1080p-GRP.mkv', 'S01E02.mkv'], ['ignore_unknown' => true], ['1080p', 'unknown'], ['uniform', 'skipped']];
        yield 'an unnamed file in a mixed season, unknown ignored' => [['S01E01.1080p-GRP.mkv', 'S01E02.1080p-GRP.mkv', 'S01E03.720p-GRP.mkv', 'S01E04.mkv'], ['ignore_unknown' => true], ['1080p', '1080p', '720p', 'unknown'], ['majority', 'majority', 'matched', 'skipped']];
    }

    /**
     * @param list<string> $names
     * @param array<string, mixed> $options
     * @param list<string> $resolutions
     * @param list<string> $verdicts
     */
    #[DataProvider('nameForms')]
    public function testEachNameFormReadsItsResolution(array $names, array $options, array $resolutions, array $verdicts): void
    {
        $batch = $this->batchOf(array_map(static fn(string $name): string => '/library/Show/Season 01/Show ' . $name, $names));
        $this->task($options)->processBatch($batch);

        foreach ($batch->getTaskRunFiles() as $index => $file) {
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertSame($resolutions[$index], $file->getItemDataValue('resolution'), $names[$index]);
            $verdict = match (true) {
                $outcome->resolution === ItemResolution::Skipped => 'skipped',
                $outcome->matched => 'matched',
                $batch->shouldContinueBatch() => 'majority',
                default => 'uniform',
            };
            self::assertSame($verdicts[$index], $verdict, $names[$index]);
        }
    }

    public function testAnUnnamedFileReadsTheSameInAUniformAndAMixedSeason(): void
    {
        $uniform = $this->batchOf(['/library/Show/Season 01/S01E01.1080p.mkv', '/library/Show/Season 01/S01E02.mkv']);
        $mixed = $this->batchOf(['/library/Show/Season 02/S02E01.1080p.mkv', '/library/Show/Season 02/S02E02.720p.mkv', '/library/Show/Season 02/S02E03.mkv']);
        $task = $this->task(['ignore_unknown' => true]);
        $task->processBatch($uniform);
        $task->processBatch($mixed);

        $inUniform = $uniform->getOutcome($uniform->getTaskRunFiles()[1]);
        $inMixed = $mixed->getOutcome($mixed->getTaskRunFiles()[2]);
        self::assertNotNull($inUniform);
        self::assertNotNull($inMixed);
        self::assertSame(ItemResolution::Skipped, $inUniform->resolution);
        self::assertSame(ItemResolution::Skipped, $inMixed->resolution);
        self::assertSame($inUniform->report?->toJson(), $inMixed->report?->toJson());
    }

    public function testASecondTitleUsesItsOwnResolutions(): void
    {
        $task = $this->task();
        $first = $this->batchOf(['/library/First/S01E01.1080p.mkv', '/library/First/S01E02.720p.mkv']);
        $second = $this->batchOf(['/library/Second/S01E01.2160p.mkv', '/library/Second/S01E02.2160p.mkv']);
        $task->processBatch($first);
        $task->processBatch($second);

        self::assertSame('1080p, one of 2 resolutions in the season', $first->getOutcome($first->getTaskRunFiles()[0])?->report?->summary);
        foreach ($second->getTaskRunFiles() as $file) {
            $outcome = $second->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertFalse($outcome->hasEffect());
            self::assertSame("The season's episodes are all 2160p", $outcome->report?->summary);
        }
    }
}

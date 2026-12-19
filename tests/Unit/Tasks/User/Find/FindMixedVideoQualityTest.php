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
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Release\ReleaseFactsParser;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseNames;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Find\EpisodeLabelResolver;
use App\Tasks\User\Find\FindMixedVideoQuality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;

/** Mixed seasons match differing files and retain their comparison reports. */
final class FindMixedVideoQualityTest extends TestCase
{
    use BuildsTaskFacts;
    use \Tests\Support\Tasks\SeasonFinderCharacterization;

    #[DataProvider('seasonCases')]
    public function testSeasonOutputsStayTheSame(string $case): void
    {
        $this->assertSeasonCharacterization(FindMixedVideoQuality::class, $case);
    }

    /** BatchLogPresenter and Logger are both final, so this is a real, silent presenter. */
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

    /**
     * @param array<string, mixed> $options
     * @param array<string, array{0: ?int, 1: ?int}|null> $pictures Width and height per path, null for an unreadable file
     */
    private function task(array $options = [], array $pictures = []): FindMixedVideoQuality
    {
        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            static function (TaskRunFile $file) use ($pictures): Result {
                $picture = $pictures[$file->getRealPath()] ?? null;
                if ($picture === null) {
                    return Result::invalidMetadataFailure('No media information');
                }

                return Result::successWithObject(new MediaInfoRecord(videoTracks: [new MediaInfoVideo(width: $picture[0], height: $picture[1])]));
            },
        );

        return new FindMixedVideoQuality(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new ReleaseNames(new ReleaseFactsParser()),
            new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: self::createStub(MediaIdentityRepository::class))),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            self::runOptionsWith($options),
            $mediainfo,
        );
    }

    /** @param list<string> $paths */
    private function batch(array $paths): BatchContext
    {
        $items = array_map(static fn(string $p): TaskRunFile => new TaskRunFile($p), $paths);
        return new BatchContext($items);
    }

    public function testUniformQualityStopsTheBatch(): void
    {
        // Every episode is 1080p. Nothing mixed, so the batch is stopped and no file
        // is ever reported.
        $batch = $this->batch(['/lib/Show/S01E01 WEBDL-1080p.mkv', '/lib/Show/S01E02 WEBDL-1080p.mkv']);
        $task = $this->task();

        $task->beforeBatch($batch);

        self::assertFalse($batch->shouldContinueBatch(), 'a uniform-quality season must stop the batch');
    }

    public function testMixedQualityLetsTheBatchProceed(): void
    {
        // 1080p alongside 720p is exactly what this finder is for.
        $batch = $this->batch(['/lib/Show/S01E01 WEBDL-1080p.mkv', '/lib/Show/S01E02 WEBDL-720p.mkv']);
        $task = $this->task();

        $task->beforeBatch($batch);

        self::assertTrue($batch->shouldContinueBatch(), 'a mixed-quality season must NOT be stopped');
    }

    public function testProcessItemReportsAMatchForAMixedMember(): void
    {
        $batch = $this->batch(['/lib/Show/S01E01 WEBDL-1080p.mkv', '/lib/Show/S01E02 WEBDL-720p.mkv']);
        $this->task()->processBatch($batch);

        foreach ($batch->getTaskRunFiles() as $file) {
            self::assertTrue($batch->getOutcome($file)?->matched);
        }
    }

    public function testAnUnknownQualityCountsAsDistinctByDefault(): void
    {
        $batch = $this->batch(['/lib/Show/S01E01 WEBDL-1080p.mkv', '/lib/Show/S01E02.mkv']);
        $this->task()->beforeBatch($batch);

        self::assertTrue($batch->shouldContinueBatch(), 'a known quality and an unknown one is a mix');
    }

    public function testIgnoringUnknownQualitiesLeavesAKnownAndAnUnknownPairAlone(): void
    {
        $batch = $this->batch(['/lib/Show/S01E01 WEBDL-1080p.mkv', '/lib/Show/S01E02.mkv']);
        $this->task(['ignore_unknown' => true])->beforeBatch($batch);

        self::assertFalse($batch->shouldContinueBatch());
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, bool, bool, string, list<string>, list<list<string>>}> */
    public static function comparisonReports(): iterable
    {

        yield 'match' => [['Show S01E01 WEBDL-720p.mkv', 'Show S01E02 WEBDL-1080p.mkv'], [], true, false, 'WEBDL-720p, one of 2 qualities in the season', ['Quality', 'Season qualities'], [['WEBDL-720p'], ['WEBDL-720p', 'WEBDL-1080p']]];
        yield 'uniform' => [['Show S01E01 WEBDL-1080p.mkv', 'Show S01E02 WEBDL-1080p.mkv'], [], false, false, "The season's episodes are all WEBDL-1080p", ['Quality', 'Season qualities'], [['WEBDL-1080p'], ['WEBDL-1080p']]];
        yield 'single' => [['Show S01E01 WEBDL-1080p.mkv'], [], false, false, "The season's episodes are all WEBDL-1080p", ['Quality', 'Season qualities'], [['WEBDL-1080p'], ['WEBDL-1080p']]];
        yield 'unknown' => [['Show.S01E01.mkv', 'Show S01E02 WEBDL-1080p.mkv'], [], true, false, 'Unknown, one of 2 qualities in the season', ['Quality', 'Season qualities'], [['Unknown'], ['Unknown', 'WEBDL-1080p']]];
        yield 'ignored unknown' => [['Show.S01E01.mkv', 'Show S01E02 WEBDL-1080p.mkv'], ['ignore_unknown' => true], false, true, NameMark::fromStars('No quality in the filename, so *Ignore Unknown Quality* leaves the file out of the comparison'), [], []];
        yield 'all unknown' => [['Show.S01E01.mkv'], [], false, false, "The season's episodes have no quality in their filenames", ['Quality', 'Season qualities'], [['Unknown'], ['Unknown']]];
        yield 'all unknown with unknown ignored' => [['Show.S01E01.mkv', 'Show.S01E02.mkv'], ['ignore_unknown' => true], false, false, "The season's episodes have no quality in their filenames", ['Quality', 'Season qualities'], [['Unknown'], ['Unknown']]];
        yield 'uniform with unknown ignored and none unknown' => [['Show S01E01 WEBDL-1080p.mkv', 'Show S01E02 WEBDL-1080p.mkv'], ['ignore_unknown' => true], false, false, "The season's episodes are all WEBDL-1080p", ['Quality', 'Season qualities'], [['WEBDL-1080p'], ['WEBDL-1080p']]];
        yield 'known with unknown ignored' => [['Show S01E01 WEBDL-1080p.mkv', 'Show.S01E02.mkv'], ['ignore_unknown' => true], false, false, "The season's known qualities are all WEBDL-1080p", ['Quality', 'Season qualities'], [['WEBDL-1080p'], ['WEBDL-1080p']]];
        yield 'mixed with unknown ignored' => [['Show.S01E01.mkv', 'Show S01E02 WEBDL-1080p.mkv', 'Show S01E03 WEBDL-720p.mkv'], ['ignore_unknown' => true], false, true, NameMark::fromStars('No quality in the filename, so *Ignore Unknown Quality* leaves the file out of the comparison'), [], []];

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
        $batch = $this->batch($paths);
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

    /** @return iterable<string, array{array{0: ?int, 1: ?int}|null, bool, ItemResolution, ?bool, string}> */
    public static function bareSourcePictures(): iterable
    {
        yield '1080p picture' => [[1920, 1080], false, ItemResolution::Evaluated, false, "The season's episodes are all WEBDL-1080p"];
        yield 'cropped 1080p picture' => [[1920, 800], false, ItemResolution::Evaluated, false, "The season's episodes are all WEBDL-1080p"];
        yield '720p picture' => [[1280, 720], true, ItemResolution::Evaluated, true, 'WEBDL-720p, unlike the most common quality WEBDL-1080p in the season'];
        yield 'no picture size' => [[null, null], false, ItemResolution::Skipped, false, 'WEBDL with no resolution in the filename or the media information'];
        yield 'unreadable media information' => [null, false, ItemResolution::Skipped, false, 'WEBDL with no resolution in the filename or the media information'];
    }

    /** @param array{0: ?int, 1: ?int}|null $picture */
    #[DataProvider('bareSourcePictures')]
    public function testABareSourceTakesItsResolutionFromThePicture(?array $picture, bool $mixed, ItemResolution $resolution, ?bool $matched, string $summary): void
    {
        $bare = '/library/Show/Season 01/Show S01E04 WEB-DL.mkv';
        $paths = [
            '/library/Show/Season 01/Show S01E01 WEBDL-1080p.mkv',
            '/library/Show/Season 01/Show S01E02 WEBDL-1080p.mkv',
            '/library/Show/Season 01/Show S01E03 WEBDL-1080p.mkv',
            $bare,
        ];
        $batch = $this->batch($paths);
        $this->task([], $picture === null ? [] : [$bare => $picture])->processBatch($batch);

        $outcomes = [];
        foreach ($batch->getTaskRunFiles() as $file) {
            $outcomes[$file->getRealPath()] = $batch->getOutcome($file);
        }
        $outcome = $outcomes[$bare];
        self::assertNotNull($outcome);
        self::assertSame($resolution, $outcome->resolution);
        self::assertSame($matched, $outcome->matched);
        self::assertSame($summary, $outcome->report?->summary);
        $peerSummary = $mixed ? 'WEBDL-1080p, the most common quality in the season' : "The season's episodes are all WEBDL-1080p";
        foreach (array_slice($paths, 0, 3) as $path) {
            $peer = $outcomes[$path];
            self::assertNotNull($peer, $path);
            self::assertFalse($peer->matched, $path);
            self::assertSame($peerSummary, $peer->report?->summary, $path);
        }
    }

    public function testAFileWithAResolutionInItsNameNeverReadsTheMediaInformation(): void
    {
        $mediainfo = $this->createMock(MediaInfoService::class);
        $mediainfo->expects(self::never())->method('getMediaInfoWithInMemoryFallback');
        $task = new FindMixedVideoQuality(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new ReleaseNames(new ReleaseFactsParser()),
            new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: self::createStub(MediaIdentityRepository::class))),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            self::runOptionsWith([]),
            $mediainfo,
        );

        $task->beforeBatch($this->batch(['/lib/Show/S01E01 WEBDL-1080p.mkv', '/lib/Show/S01E02.mkv']));
    }
}

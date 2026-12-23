<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\ReleaseSampleRule;
use App\Library\Files\SampleVideoFacts;
use App\Library\Files\VideoCopyRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseSamples;
use App\Tasks\Facts\VideoCopies;
use App\Tasks\User\Find\AbstractDuplicateVideoFinder;
use App\Tasks\User\Find\FindDuplicateEpisodeFiles;
use App\Tasks\User\Find\FindDuplicateMovieFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * A file is a duplicate when another live video holds its episode or its film at the same resolution
 * and dynamic range. A copy at another resolution or dynamic range is a version a person keeps on
 * purpose while its Compare Across option is off, which it is by default, and a film's copy of another
 * edition is set apart while Compare Across Editions is off.
 */
final class FindDuplicateVideoFilesTest extends TestCase
{
    use BuildsTaskFacts;

    private const string OWN = '/tv/Show/Season 01/Show - S01E01.mkv';

    private const string OTHER = '/tv/Show/Season 01/Show - S01E01.mp4';

    public function testACopyAtTheSameResolutionAndDynamicRangeIsADuplicate(): void
    {
        $outcome = $this->episode([self::OWN => self::picture(1920, 1080), self::OTHER => self::picture(1920, 1080)]);

        self::assertTrue($outcome->matched);
        self::assertSame('1 other file also holds this episode at 1080p SDR', $outcome->report?->summary);
        self::assertSame([['Duplicates', ['Show - S01E01.mp4']]], self::tags($outcome));
    }

    public function testACopyAtAnotherResolutionIsAVersion(): void
    {
        $outcome = $this->episode([self::OWN => self::picture(3840, 2160), self::OTHER => self::picture(1920, 1080)]);

        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->isSkipped());
        self::assertSame('Every other file of this episode is a version at another resolution or dynamic range', $outcome->report?->summary);
        self::assertSame([['Versions', ['Show - S01E01.mp4 (1080p SDR)']]], self::tags($outcome));
    }

    public function testACopyInAnotherDynamicRangeIsAVersion(): void
    {
        $outcome = $this->episode([self::OWN => self::picture(3840, 2160, 'SMPTE ST 2086', 'HDR10'), self::OTHER => self::picture(3840, 2160)]);

        self::assertFalse($outcome->matched);
        self::assertSame([['Versions', ['Show - S01E01.mp4 (4K SDR)']]], self::tags($outcome));
    }

    public function testWithTheOptionsOffEveryCopyIsADuplicate(): void
    {
        $pictures = [self::OWN => self::picture(3840, 2160, 'SMPTE ST 2086', 'HDR10'), self::OTHER => self::picture(1920, 1080)];

        self::assertFalse($this->episode($pictures, ['compare_across_resolutions' => true])->matched, 'The dynamic range still sets it apart.');
        self::assertFalse($this->episode($pictures, ['compare_across_dynamic_ranges' => true])->matched, 'The resolution still sets it apart.');
        self::assertTrue($this->episode($pictures, ['compare_across_resolutions' => true, 'compare_across_dynamic_ranges' => true])->matched);
    }

    /** Comparing across is more than the name says, so every such option is off and under Advanced. */
    public function testEveryCompareAcrossOptionIsOffAndFolded(): void
    {
        foreach ([FindDuplicateEpisodeFiles::class => 2, FindDuplicateMovieFiles::class => 3] as $class => $count) {
            $definition = (new TaskRegistry())->all()[TaskKeys::of($class)];
            $defaults = $definition->getDefaultOptions();
            $folded = [];
            foreach ($definition->getOptionsSchema() as $field) {
                $key = is_array($field) ? Cast::toString($field['key'] ?? '') : '';
                if (str_starts_with($key, 'compare_across_')) {
                    self::assertFalse($defaults[$key] ?? null, $class . ' ' . $key);
                    $folded[$key] = is_array($field) && ($field['folded'] ?? false) === true;
                }
            }
            self::assertCount($count, $folded, $class);
            self::assertNotContains(false, $folded, $class . ' folds every Compare Across option.');
        }
    }

    public function testAnEpisodeOfOneFileNeedsNothing(): void
    {
        $outcome = $this->episode([self::OWN => self::picture(1920, 1080)]);

        self::assertFalse($outcome->matched);
        self::assertSame('No other file holds this episode', $outcome->report?->summary);
    }

    public function testAFileOnNoEpisodeWasNotChecked(): void
    {
        $outcome = $this->decide(new FindDuplicateEpisodeFiles(...$this->dependencies(MediaKind::Series, ['placed' => false, 'edition' => null, 'copies' => []], [], [])), self::OWN);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file is on no episode', $outcome->report?->summary);
        self::assertTrue(BlockedReasons::contain(FindDuplicateEpisodeFiles::class, 'The file is on no episode'));
    }

    public function testAFileInAnotherKindOfLibraryIsLeftAlone(): void
    {
        $outcome = $this->decide(new FindDuplicateEpisodeFiles(...$this->dependencies(MediaKind::Movie, self::copies([self::OTHER]), [], [])), self::OWN);

        self::assertFalse($outcome->matched);
        self::assertSame('This task checks episode files only', $outcome->report?->summary);
    }

    /** A copy whose picture could not be read is neither a duplicate nor a version, so the file was not checked. */
    public function testACopyWithNoPictureLeavesTheFileUnchecked(): void
    {
        $outcome = $this->episode([self::OWN => self::picture(1920, 1080), self::OTHER => new MediaInfoRecord()]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Another file of this episode could not be compared', $outcome->report?->summary);
        self::assertSame([['Not compared', ['Show - S01E01.mp4']]], self::tags($outcome));
        self::assertTrue(BlockedReasons::contain(FindDuplicateEpisodeFiles::class, 'Another file of this episode could not be compared'));
    }

    /** A time limit that ended the read of a copy says nothing of the copy, so the file waits for the next run. */
    public function testATimeLimitThatEndedTheReadOfACopyIsTheFilesStop(): void
    {
        $dependencies = $this->dependencies(MediaKind::Series, self::copies([self::OTHER]), [], []);
        $dependencies[3] = self::createStub(MediaInfoService::class);
        $dependencies[3]->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(static fn(TaskRunFile $file): Result => $file->getRealPath() === self::OWN
            ? Result::successWithObject(self::picture(1920, 1080))
            : Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit));

        $result = (new FindDuplicateEpisodeFiles(...$dependencies))->processItem(new TaskRunFile(self::OWN));

        self::assertSame(RunStop::TimeLimit, WorkStops::in($result));
    }

    public function testAFilmOfAnotherEditionIsSetApart(): void
    {
        $own = '/movies/Film (2010)/Film (2010).mkv';
        $cut = "/movies/Film (2010)/Film (2010) {edition-Director's Cut}.mkv";
        $copies = ['placed' => true, 'edition' => null, 'copies' => [['path' => $cut, 'edition' => "Director's Cut"]]];
        $pictures = [$own => self::picture(1920, 1080), $cut => self::picture(1920, 1080)];

        $apart = $this->decide(new FindDuplicateMovieFiles(...$this->dependencies(MediaKind::Movie, $copies, $pictures, [])), $own);
        self::assertFalse($apart->matched);
        self::assertSame('Every other file of this film is another edition or a version', $apart->report?->summary);
        self::assertSame([['Other editions', ["Film (2010) {edition-Director's Cut}.mkv (Director's Cut)"]]], self::tags($apart));

        $compared = $this->decide(new FindDuplicateMovieFiles(...$this->dependencies(MediaKind::Movie, $copies, $pictures, ['compare_across_editions' => true])), $own);
        self::assertTrue($compared->matched);
        self::assertSame('1 other file also holds this film at 1080p SDR', $compared->report?->summary);
    }

    public function testTheSameEditionInAnotherCaseIsOneEdition(): void
    {
        $own = '/movies/Film (2010)/Film (2010) Extended.mkv';
        $other = '/movies/Film (2010)/Film (2010) EXTENDED.mp4';
        $copies = ['placed' => true, 'edition' => 'Extended', 'copies' => [['path' => $other, 'edition' => 'extended']]];
        $pictures = [$own => self::picture(1920, 1080), $other => self::picture(1920, 1080)];

        self::assertTrue($this->decide(new FindDuplicateMovieFiles(...$this->dependencies(MediaKind::Movie, $copies, $pictures, [])), $own)->matched);
    }

    public function testAFilmsExtraIsNotChecked(): void
    {
        $outcome = $this->decide(new FindDuplicateMovieFiles(...$this->dependencies(MediaKind::Movie, ['placed' => false, 'edition' => null, 'copies' => []], [], [])), '/movies/Film (2010)/Trailers/Trailer.mkv');

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file is an extra, not the film', $outcome->report?->summary);
    }

    /**
     * A release's sample beside the film is no copy of it, because Remove Release Leftover Files moves
     * it to the trash by the same rule: on lab guest 1462 the finder listed the one-minute
     * second.film.2001-sample.mkv as "1 other file also holds this film at 360p SDR".
     */
    public function testAReleasesSampleIsNoCopyOfTheFilm(): void
    {
        $own = '/movies/Second Film (2001)/Second Film (2001).mp4';
        $sample = '/movies/Second Film (2001)/second.film.2001-sample.mkv';
        $copies = ['placed' => true, 'edition' => null, 'copies' => [['path' => $sample, 'edition' => null]]];
        $pictures = [$own => self::picture(640, 360), $sample => self::picture(640, 360)];

        $outcome = $this->decide(new FindDuplicateMovieFiles(...$this->dependencies(MediaKind::Movie, $copies, $pictures, [], [$sample => 60.0])), $own);

        self::assertFalse($outcome->matched);
        self::assertSame('No other file holds this film', $outcome->report?->summary);
        self::assertSame([['Samples', ['second.film.2001-sample.mkv (1 minute)']]], self::tags($outcome));
    }

    /** The sample itself is no copy of its episode either, so its own run lists nothing. */
    public function testAReleasesSampleIsNotComparedWithItsEpisode(): void
    {
        $sample = '/tv/Show/Season 01/Sample/Show - S01E01 sample.mkv';
        $outcome = $this->decide(new FindDuplicateEpisodeFiles(...$this->dependencies(MediaKind::Series, self::copies([self::OWN]), [$sample => self::picture(1920, 1080), self::OWN => self::picture(1920, 1080)], [], [$sample => 90.0])), $sample);

        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->isSkipped());
        self::assertSame("The file is a release's sample", $outcome->report?->summary);
    }

    /**
     * A video named a sample that runs longer than five minutes, or that a media manager or a media
     * server lists, is no sample to Remove Release Leftover Files, so it is still compared.
     */
    public function testAVideoNamedASampleThatTheRuleDoesNotCountIsStillCompared(): void
    {
        $sample = '/tv/Show/Season 01/Show - S01E01.sample.mkv';
        $pictures = [self::OWN => self::picture(1920, 1080), $sample => self::picture(1920, 1080)];

        $long = $this->decide(new FindDuplicateEpisodeFiles(...$this->dependencies(MediaKind::Series, self::copies([$sample]), $pictures, [], [$sample => 1320.0])), self::OWN);
        self::assertTrue($long->matched, 'A 22-minute video named a sample is an episode.');

        $listed = $this->decide(new FindDuplicateEpisodeFiles(...$this->dependencies(MediaKind::Series, self::copies([$sample]), $pictures, [], [$sample => 60.0], listed: true)), self::OWN);
        self::assertTrue($listed->matched, 'A video Sonarr lists is one of its files.');
    }

    public function testAFailedReadOfTheCopiesIsAFailure(): void
    {
        [$config, $logger, $handler, $service, , $lookups, $options, $query, $samples] = $this->dependencies(MediaKind::Series, self::copies([]), [], []);
        $repository = self::createStub(VideoCopyRepository::class);
        $repository->method('episodeCopies')->willReturn(Result::databaseFailure('locked'));
        $task = new FindDuplicateEpisodeFiles($config, $logger, $handler, $service, new VideoCopies($repository, $lookups), $lookups, $options, $query, $samples);

        self::assertTrue($task->processItem(new TaskRunFile(self::OWN))->isFailure());
    }

    /**
     * @param array<string, MediaInfoRecord> $pictures The first is the run's file, the rest its copies.
     * @param array<string, mixed> $options
     */
    private function episode(array $pictures, array $options = []): ProcessOutcome
    {
        $paths = array_keys($pictures);
        $task = new FindDuplicateEpisodeFiles(...$this->dependencies(MediaKind::Series, self::copies(array_slice($paths, 1)), $pictures, $options));

        return $this->decide($task, $paths[0]);
    }

    private function decide(AbstractDuplicateVideoFinder $task, string $path): ProcessOutcome
    {
        $file = new TaskRunFile($path);
        $batch = new BatchContext([$file]);
        $task->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return $outcome;
    }

    /**
     * @param array{placed: bool, edition: ?string, copies: list<array{path: string, edition: ?string}>} $copies
     * @param array<string, MediaInfoRecord> $pictures
     * @param array<string, mixed> $options
     * @param array<string, float> $lengths The length in seconds MediaInfo read of each video, by its path.
     * @return array{Config, LoggerInterface, ResultHandler, MediaInfoService, VideoCopies, \App\Tasks\Facts\LibraryLookups, TaskRunOptions, \App\Tasks\Facts\LiveFileQuery, ReleaseSamples}
     */
    private function dependencies(MediaKind $kind, array $copies, array $pictures, array $options, array $lengths = [], bool $listed = false): array
    {
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => implode('/', array_slice(explode('/', $path), 0, 3)));
        $facts = self::createStub(SampleVideoFacts::class);
        $facts->method('ofPath')->willReturnCallback(static fn(string $path): Result => Result::successWithArray(['seconds' => $lengths[$path] ?? null, 'listed' => $listed]));
        $facts->method('of')->willReturn(Result::successWithArray(['seconds' => null, 'listed' => false]));
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            static fn(TaskRunFile $file): Result => Result::successWithObject($pictures[$file->getRealPath()] ?? new MediaInfoRecord(), 'ok'),
        );
        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn($kind);
        $lookups = self::libraryLookups(mediaTypeClassifier: $classifier);
        $repository = self::createStub(VideoCopyRepository::class);
        $repository->method('episodeCopies')->willReturn(Result::successWithArray($copies, 'ok'));
        $repository->method('movieCopies')->willReturn(Result::successWithArray($copies, 'ok'));

        return [
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $service,
            new VideoCopies($repository, $lookups),
            $lookups,
            $runOptions,
            LiveFileQueryFactory::create(),
            new ReleaseSamples(new ReleaseSampleRule($titles, $facts)),
        ];
    }

    /**
     * @param list<string> $paths
     * @return array{placed: bool, edition: ?string, copies: list<array{path: string, edition: ?string}>}
     */
    private static function copies(array $paths): array
    {
        return ['placed' => true, 'edition' => null, 'copies' => array_map(static fn(string $path): array => ['path' => $path, 'edition' => null], $paths)];
    }

    private static function picture(int $width, int $height, ?string $hdr = null, ?string $compatibility = null): MediaInfoRecord
    {
        return new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamOrder: 0, format: 'HEVC', hdrFormat: $hdr, hdrFormatCompatibility: $compatibility, width: $width, height: $height, frameRate: 23.976)]);
    }

    /** @return list<array{string, list<string>}> */
    private static function tags(ProcessOutcome $outcome): array
    {
        $tags = [];
        foreach ($outcome->report->details ?? [] as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $tags[] = [$detail->label, array_column($detail->items, 'text')];
            }
        }

        return $tags;
    }
}

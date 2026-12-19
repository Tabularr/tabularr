<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsASplitEpisodeResolver;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * SplitMultiEpisodeFile decides whether a file is worth splitting and where to cut
 * it, then hands the cuts to MediaSplitter. This pins the DECISION side of that:
 *
 * - a filename that is not multi-episode, or unreadable duration, or no cut points
 * -> the right no-op / failure, never a spurious split;
 * - a forced dry run -> cut points ARE computed and it reports "would change"
 * without touching the file.
 *
 * The cut and install paths are covered by SplitMultiEpisodeFileStagingTest, which drives
 * a scripted ffmpeg. Every path exercised below returns before MediaSplitter is called,
 * so the real, never-invoked splitter instance is harmless.
 *
 * The episodes come from SplitEpisodeResolver. A TaskRunFile built here has no database
 * identity resolver attached, so its entry list is empty and the resolver falls back to
 * EpisodeParser, which is the path a file no scan could read takes.
 *
 * Uses the real SplitSegmentNamer (final) with genuine filenames and the real
 * BlackScreenDetector (final), which short-circuits to a not-found failure on an
 * absent path. So no ffmpeg process is ever spawned.
 */
final class SplitMultiEpisodeFileTest extends TestCase
{
    use BuildsASplitEpisodeResolver;
    use CreatesTemporaryDirectories;

    // A real two-episode filename under a path that does not exist on disk, so the
    // black-screen detector returns file-not-found (no ffmpeg) rather than scanning.
    private const string TWO_EP = '/nonexistent-xyz/Show/Season 01/Show S01E01-E02 Both Titles.mkv';
    private const string SINGLE = '/nonexistent-xyz/Show/Season 01/Ordinary Movie.mkv';

    /** Splitting reports each early decision and the dry run's part count. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        $resolver = null;
        $file = null;
        if (in_array($case, ['no season', 'no filename number'], true)) {
            $identity = self::createStub(\App\Library\Identity\MediaIdentityRepository::class);
            $identity->method('findEntryById')->willReturnCallback(static fn(int $id): Result => Result::successWithArray(['number' => $id, 'media_volume_id' => 10]));
            $identity->method('findVolumeById')->willReturn(Result::successWithArray(['number' => $case === 'no season' ? null : 1]));
            $resolver = new \App\MediaProcessing\Splitting\SplitEpisodeResolver($identity, self::createStub(\App\Library\Identity\MediaItemIdentityResolver::class), self::createStub(LoggerInterface::class));
            $file = new TaskRunFile('/private/Show/episodes.mkv');
            $file->setDbIdentityResolver(static fn(): array => ['media_entry_ids' => [1, 2]]);
        }
        $path = match ($case) {
            'single' => '/private/Show/Show S01E01.mkv', 'no episodes' => self::SINGLE, default => self::TWO_EP,
        };
        $info = $case === 'probe failure' ? Result::commandFailure('tool output /private/file') : $this->mediainfoOk($case === 'duration' ? 0.0 : 3600.0);
        $result = $this->task($info, allowUnconfirmedCuts: $case !== 'review', dryRun: $case !== 'cut failure', resolver: $resolver)->processItem($file ?? new TaskRunFile($path));
        if (in_array($case, ['duration', 'probe failure', 'cut failure'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($case === 'duration' ? 'Could not read the duration' : ($case === 'cut failure' ? 'Could not split the file' : 'Could not read the MediaInfo'), $report->summary);
            self::assertStringNotContainsString('/private', $report->summary);
            if ($case === 'probe failure') {
                self::assertStringContainsString('tool output', $report->details[0]->text);
            }
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        if ($case === 'review') {
            // Nothing confirms the cut and Allow Unconfirmed Cuts is off, so the file is left as it is.
            self::assertTrue($outcome->isSkipped());
            self::assertSame('No black screen or chapter mark near 30:00, so the file is not split', $outcome->report?->summary);
            return;
        }
        self::assertSame(\App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertFalse($outcome->changed);
        self::assertFalse($outcome->matched);
        self::assertSame($case === 'dry', $outcome->wouldChange);
        self::assertSame(match ($case) {
            'single' => 'The file holds 1 episode', 'no episodes' => 'The file holds 0 episodes', 'no season' => 'The episodes belong to no season', 'no filename number' => 'The filename carries no episode number', default => 'Would split into 2 parts',
        }, $outcome->report?->summary);
        if ($case === 'dry') {
            self::assertSame('No black screen or chapter mark near 30:00, so the cut is at the exact half.', $outcome->report->details[0]->text);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['single', 'no episodes', 'no season', 'no filename number', 'duration', 'probe failure', 'cut failure', 'dry', 'review'] as $case) {
            yield $case => [$case];
        }
    }

    /**
     * @param Result<MediaInfoRecord> $mediainfo
     * @param array<string, mixed> $options
     */
    private function task(Result $mediainfo, bool $allowUnconfirmedCuts, bool $dryRun, ?TrashPathProvider $trashPaths = null, ?\App\MediaProcessing\Splitting\SplitEpisodeResolver $resolver = null, ?CommandRunner $ffmpeg = null, array $options = [], ?\App\MediaProcessing\Splitting\FaintCutDetector $faint = null, ?\App\MediaProcessing\Splitting\SeriesEpisodeLength $series = null, ?\App\MediaProcessing\Pipeline\Processors\FfprobeClient $ffprobe = null, ?CommandRunner $splitRunner = null): SplitMultiEpisodeFile
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $config->method('getTrashDir')->willReturn('');
        $masterOptions->method('isDebug')->willReturn(false);
        $masterOptions->method('isDryRun')->willReturn($dryRun);

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn($mediainfo);

        $execCommand = self::createStub(CommandRunner::class);
        $resultHandler = self::createStub(ResultHandler::class);
        $logger = self::createStub(LoggerInterface::class);

        $detector = new BlackScreenDetector($ffmpeg ?? $execCommand, $resultHandler, $logger, ToolPaths::offPath());
        $splitter = new MediaSplitter(
            new SplitSegmentNamer(),
            $splitRunner ?? $execCommand,
            $resultHandler,
            $logger,
            ToolPaths::offPath(),
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused/.tmp/source.mkv'),
            namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
            partWriter: \Tests\Support\SplitPartWriterFactory::plain(),
        );

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options + ['allow_unconfirmed_cuts' => $allowUnconfirmedCuts]);

        return new SplitMultiEpisodeFile(
            $config,
            $logger,
            $resultHandler,
            $mediainfoService,
            $splitter,
            \Tests\Support\SplitCutFinderFactory::with($detector, $ffprobe ?? self::keyframeEverySecond(), $faint),
            $resolver ?? $this->resolverParsingFromTheFilename(),
            new SplitSegmentNamer(),
            $trashPaths ?? $this->trashPaths(),
            $runOptions,
            self::createStub(StagedOutputInstaller::class),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
            \Tests\Support\SplitSubtitleCutters::findingNone(),
            self::createStub(\App\MediaProcessing\Splitting\SplitSidecarRows::class),
            self::createStub(\App\Tasks\Staging\StagedOutputHolder::class),
            \Tests\Support\SidecarFilesFactory::findingNothing(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
            $series ?? \Tests\Support\SeriesEpisodeLengths::unknown(),
        );
    }

    /**
     * An ffprobe that finds no chapter mark and a keyframe at every whole second, as a video with a
     * short group of pictures has, so a part starts near its cut and its row says nothing of how far.
     */
    private static function keyframeEverySecond(): \App\MediaProcessing\Pipeline\Processors\FfprobeClient
    {
        $probe = self::createStub(\App\MediaProcessing\Pipeline\Processors\FfprobeClient::class);
        $probe->method('chapterStarts')->willReturn(Result::successWithArray([]));
        $probe->method('keyframeTimes')->willReturnCallback(static fn(string $path, float $from, float $to): Result => Result::successWithArray([
            'times' => array_map(floatval(...), range((int) ceil($from), (int) floor($to))),
            'frame' => 0.04,
        ]));

        return $probe;
    }

    /**
 * @param ?float $duration
 * @return Result<MediaInfoRecord>
 */
    private function mediainfoOk(?float $duration): Result
    {
        return Result::successWithObject(
            new MediaInfoRecord(general: new MediaInfoGeneral(duration: $duration)),
            'ok',
        );
    }

    /**
     * Split Only Multi-Episode Filenames is on by default, so a file whose name names one
     * episode is left alone even when Sonarr links it to two, and turned off, the file is split.
     */
    public function testAFileWhoseNameNamesOneEpisodeIsSplitOnlyWhenTheOptionIsOff(): void
    {
        self::assertTrue((new \ReflectionClass(SplitMultiEpisodeFile::class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance()->defaults[SplitMultiEpisodeFile::ONLY_MULTI_EPISODE_NAMES]);
        $identity = self::createStub(\App\Library\Identity\MediaIdentityRepository::class);
        $identity->method('findEntryById')->willReturnCallback(static fn(int $id): Result => Result::successWithArray(['number' => $id, 'media_volume_id' => 10]));
        $identity->method('findVolumeById')->willReturn(Result::successWithArray(['number' => 1]));
        $resolver = new \App\MediaProcessing\Splitting\SplitEpisodeResolver($identity, self::createStub(\App\Library\Identity\MediaItemIdentityResolver::class), self::createStub(LoggerInterface::class));
        $file = static function (): TaskRunFile {
            $file = new TaskRunFile('/nonexistent-xyz/Show/Season 01/Show - S01E01 - Both Halves.mkv');
            $file->setDbIdentityResolver(static fn(): array => ['media_entry_ids' => [1, 2]]);

            return $file;
        };

        $left = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: true, dryRun: true, resolver: $resolver)->processItem($file());
        self::assertTrue($left->isSuccess());
        self::assertFalse($left->getValue()->wouldChange);
        self::assertSame('The name has no multi-episode format, such as S01E01-E02', $left->getValue()->report?->summary);

        $split = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: true, dryRun: true, resolver: $resolver, options: [SplitMultiEpisodeFile::ONLY_MULTI_EPISODE_NAMES => false])->processItem($file());
        self::assertTrue($split->isSuccess());
        self::assertSame('Would split into 2 parts', $split->getValue()->report?->summary);
    }

    public function testNonMultiEpisodeFilenameIsARealNoOp(): void
    {
        $result = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: false, dryRun: false)
            ->processItem(new TaskRunFile(self::SINGLE));

        self::assertTrue($result->isSuccess(), 'a non-multi-episode file is nothing to split');
        self::assertFalse($result->getValue()->wouldChange, 'this is a real skip, not the dry-run gate');
    }

    public function testMediaInfoFailureIsPropagated(): void
    {
        $result = $this->task(Result::commandFailure('mediainfo unavailable'), allowUnconfirmedCuts: false, dryRun: false)
            ->processItem(new TaskRunFile(self::TWO_EP));

        self::assertTrue($result->isFailure(), 'a mediainfo failure must not be swallowed');
    }

    public function testZeroDurationIsAnInvalidMetadataFailure(): void
    {
        $result = $this->task($this->mediainfoOk(0.0), allowUnconfirmedCuts: false, dryRun: false)
            ->processItem(new TaskRunFile(self::TWO_EP));

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidMetadataFailure(), 'no positive duration cannot be split');
    }

    /**
     * With Search for Weaker Signs on, a nearly black screen places the cut nothing confirms, so the
     * skip names it as the place Allow Unconfirmed Cuts would cut, and with that option on the row
     * says the cut is there.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('weakerSignTexts')]
    public function testAWeakerSignIsWhereTheUnconfirmedCutFalls(bool $allow, string $text): void
    {
        $ffmpeg = self::createStub(CommandRunner::class);
        $output = '';
        $ffmpeg->method('output')->willReturnCallback(static function () use (&$output): string {
            return $output;
        });
        $ffmpeg->method('run')->willReturnCallback(static function (\App\Core\Process\CommandLine $command) use (&$output): Result {
            $argv = $command->argv();
            $from = (float) $argv[(int) array_search('-ss', $argv, true) + 1];
            // The window holds no black screen, and a nearly black screen from 1850 to 1850.4.
            $output = str_contains(implode(' ', $argv), 'scdet')
                ? sprintf('[blackdetect @ 0x1] black_start:%s black_end:%s black_duration:0.4', 1850.0 - $from, 1850.4 - $from)
                : '';

            return Result::success();
        });
        $faint = new \App\MediaProcessing\Splitting\FaintCutDetector($ffmpeg, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath());

        $outcome = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: $allow, dryRun: true, ffmpeg: $ffmpeg, options: [SplitMultiEpisodeFile::SEARCH_FOR_WEAKER_SIGNS => true], faint: $faint)
            ->processItem(new TaskRunFile(self::TWO_EP))->getValue();

        self::assertNotNull($outcome->report);
        self::assertContains($text, array_map(static fn($detail) => $detail->text, $outcome->report->details));
        // Choose Where to Cut opens on the even share and draws the nearly black screen as a mark,
        // because it never opens on a place Tabularr picked and did not cut at.
        if (!$allow) {
            self::assertSame([1800.0], $outcome->report->adjustment['cuts'] ?? null);
            self::assertSame([[1850.0, 1850.4]], $outcome->report->adjustment['faint'] ?? null);
        }
    }

    /** @return iterable<string, array{bool, string}> */
    public static function weakerSignTexts(): iterable
    {
        yield 'Allow Unconfirmed Cuts off' => [false, NameMark::fromStars('Turn on *Allow Unconfirmed Cuts* to cut it at the nearly black screen at 30:50, or set the cuts yourself with *Choose Where to Cut*.')];
        yield 'Allow Unconfirmed Cuts on' => [true, 'No black screen or chapter mark near 30:00, so the cut is at the nearly black screen at 30:50.'];
    }

    /**
     * A file of three episodes whose first cut nothing places and whose second a nearly black
     * screen places names both places, the first as the even share of the runtime it stays at.
     */
    public function testACutAtItsEvenShareBesideOneAtAWeakerSignIsNamedAsAShareOfTheRuntime(): void
    {
        $ffmpeg = self::createStub(CommandRunner::class);
        $output = '';
        $ffmpeg->method('output')->willReturnCallback(static function () use (&$output): string {
            return $output;
        });
        $ffmpeg->method('run')->willReturnCallback(static function (\App\Core\Process\CommandLine $command) use (&$output): Result {
            $argv = $command->argv();
            $from = (float) $argv[(int) array_search('-ss', $argv, true) + 1];
            $length = (float) $argv[(int) array_search('-t', $argv, true) + 1];
            // Only the second window, around 40:00, holds a nearly black screen, from 2450 to 2450.4.
            $output = str_contains(implode(' ', $argv), 'scdet') && $from <= 2450.0 && 2450.4 <= $from + $length
                ? sprintf('[blackdetect @ 0x1] black_start:%s black_end:%s black_duration:0.4', 2450.0 - $from, 2450.4 - $from)
                : '';

            return Result::success();
        });
        $faint = new \App\MediaProcessing\Splitting\FaintCutDetector($ffmpeg, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath());

        $outcome = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: false, dryRun: true, ffmpeg: $ffmpeg, options: [SplitMultiEpisodeFile::SEARCH_FOR_WEAKER_SIGNS => true], faint: $faint)
            ->processItem(new TaskRunFile('/nonexistent-xyz/Show/Season 01/Show S01E01-E03 Three Titles.mkv'))->getValue();

        self::assertNotNull($outcome->report);
        self::assertContains(
            NameMark::fromStars('Turn on *Allow Unconfirmed Cuts* to cut it at the even share of the runtime at 20:00 and the nearly black screen at 40:50, or set the cuts yourself with *Choose Where to Cut*.'),
            array_map(static fn($detail) => $detail->text, $outcome->report->details),
        );
    }

    /**
     * A file left whole because nothing confirms a cut says too what the search could not use,
     * here the search for nearly black screens that Search for Weaker Signs turns on, which failed.
     */
    public function testAFileLeftWholeSaysWhatTheSearchCouldNotUse(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::commandFailure('No such filter: scdet'));
        $faint = new \App\MediaProcessing\Splitting\FaintCutDetector($runner, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath());

        $outcome = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: false, dryRun: true, options: [SplitMultiEpisodeFile::SEARCH_FOR_WEAKER_SIGNS => true], faint: $faint)
            ->processItem(new TaskRunFile(self::TWO_EP))->getValue();

        self::assertTrue($outcome->isSkipped());
        self::assertNotNull($outcome->report);
        self::assertSame(
            [NameMark::fromStars('Turn on *Allow Unconfirmed Cuts* to cut it at the exact half, or set the cuts yourself with *Choose Where to Cut*.'), 'The search for nearly black screens and scene changes during a silence failed, so the cuts were looked for without it.'],
            array_map(static fn($detail) => $detail->text, $outcome->report->details),
        );
    }

    /**
     * A file whose episodes' runtimes and whose series' other files both say it holds fewer
     * episodes than its name gives says so on its row, and the sentence changes no cut.
     */
    public function testAFileHoldingFewerEpisodesThanItsNameGivesSaysSoOnItsRow(): void
    {
        $identity = self::createStub(\App\Library\Identity\MediaIdentityRepository::class);
        $identity->method('findEntryById')->willReturnCallback(static fn(int $id): Result => Result::successWithArray(['number' => $id, 'media_volume_id' => 10, 'duration' => 3600]));
        $identity->method('findVolumeById')->willReturn(Result::successWithArray(['number' => 1]));
        $resolver = new \App\MediaProcessing\Splitting\SplitEpisodeResolver($identity, self::createStub(\App\Library\Identity\MediaItemIdentityResolver::class), self::createStub(LoggerInterface::class));
        $file = new TaskRunFile(self::TWO_EP);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 7, 'media_entry_ids' => [1, 2]]);

        $outcome = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: true, dryRun: true, resolver: $resolver, series: \Tests\Support\SeriesEpisodeLengths::of(3500.0))
            ->processItem($file)->getValue();

        self::assertSame('Would split into 2 parts', $outcome->report?->summary);
        self::assertStringContainsString(
            'The file may hold 1 episode, not the 2 its name gives, because it runs 1:00:00, about as long as 1 episode of the series usually runs, while the runtimes stored for the 2 episodes in its name add up to 2:00:00.',
            implode(' ', array_map(static fn($detail): string => (string) $detail->text, $outcome->report->details)),
        );
    }

    /**
     * A cut the task found is sent to FFmpeg at the keyframe nearest it, a thousandth of a second
     * before, so the part after it starts on that keyframe and not on the next one.
     */
    public function testACutIsSentAtTheKeyframeNearestIt(): void
    {
        $folder = $this->createTemporaryDirectory('split-keyframe');
        $file = $folder . '/Show S01E01-E02 Both Titles.mkv';
        file_put_contents($file, 'video');
        $argv = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (\App\Core\Process\CommandLine $command) use (&$argv): Result {
            $argv[] = $command->argv();

            return Result::commandFailure('stand-in ffmpeg');
        });
        $runner->method('output')->willReturn('');
        // Nothing confirms the cut, so with Allow Unconfirmed Cuts on it is the exact half, 1800,
        // and the keyframe at 1797.52 is nearer than the one at 1805.
        $probe = \Tests\Support\FfprobeChaptersFactory::withKeyframes([], [1790.0, 1797.52, 1805.0]);

        $result = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: true, dryRun: false, ffmpeg: $runner, ffprobe: $probe, splitRunner: $runner)
            ->processItem(new TaskRunFile($file));
        self::assertFalse($result->isSuccess(), 'The stand-in FFmpeg writes no parts, so the split fails after it ran.');

        $segments = array_values(array_filter($argv, static fn(array $args): bool => in_array('-segment_times', $args, true)));
        self::assertNotSame([], $segments, 'The split ran FFmpeg.');
        self::assertSame('1797.519', $segments[0][(int) array_search('-segment_times', $segments[0], true) + 1]);
    }

    /**
     * No black screen or chapter mark confirms the cut and Allow Unconfirmed Cuts is off, so the
     * file is skipped, unchanged, and the reason says what would cut it.
     */
    public function testACutNothingConfirmsLeavesTheFileUnsplitWithTheOptionOff(): void
    {
        $result = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: false, dryRun: true)
            ->processItem(new TaskRunFile(self::TWO_EP));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->wouldChange);
        self::assertSame('No black screen or chapter mark near 30:00, so the file is not split', $outcome->report?->summary);
        self::assertSame(NameMark::fromStars('Turn on *Allow Unconfirmed Cuts* to cut it at the exact half, or set the cuts yourself with *Choose Where to Cut*.'), $outcome->report->details[0]->text);
    }

    /**
     * A short file whose Expected Intro Length reaches past the search window still has its
     * black screen at the half found. The intro moves the search at most half the window, so the
     * search still covers the exact half, and the black from 0:12 to 0:15 of a 27 second file is
     * the cut.
     */
    public function testABlackScreenAtTheHalfOfAShortFileIsFound(): void
    {
        $folder = $this->createTemporaryDirectory('split-short');
        $file = $folder . '/Show S01E01-E02 Both Titles.mkv';
        file_put_contents($file, 'video');
        $ranges = [];
        $ffmpeg = self::createStub(CommandRunner::class);
        $ffmpeg->method('run')->willReturnCallback(static function (\App\Core\Process\CommandLine $command) use (&$ranges): Result {
            $ranges[] = $command->argv();

            return Result::success();
        });
        // The stand-in ffmpeg reports the black from 12 to 15 seconds where the range it is given covers it.
        $ffmpeg->method('output')->willReturnCallback(static function () use (&$ranges): string {
            $argv = end($ranges) ?: [];
            $at = array_search('-ss', $argv, true);
            $for = array_search('-t', $argv, true);
            $from = $at === false ? 0.0 : (float) $argv[$at + 1];
            $to = $for === false ? 27.0 : $from + (float) $argv[$for + 1];
            $start = max(12.0, $from);
            $end = min(15.0, $to);

            return $end > $start ? sprintf('[blackdetect @ 0x1] black_start:%.3f black_end:%.3f black_duration:%.3f', $start - $from, $end - $from, $end - $start) : '';
        });

        $result = $this->task($this->mediainfoOk(27.0), allowUnconfirmedCuts: false, dryRun: true, ffmpeg: $ffmpeg)->processItem(new TaskRunFile($file));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        // A cut a black screen confirms near where it was expected leaves no doubt to report.
        self::assertSame([], array_map(static fn($detail): string => (string) $detail->text, $report->details));
        $at = array_search('-ss', $ranges[0], true);
        self::assertNotFalse($at);
        self::assertLessThan(13.5, (float) $ranges[0][$at + 1], 'The search starts before the exact half.');
    }

    public function testForcedDryRunComputesCutsThenReportsWouldSplit(): void
    {
        // Force on supplies exact-fraction cut points even with no black-screen
        // candidate, so the decision reaches the dry-run gate: cuts exist, but the
        // file is left alone and a "would change" no-op is returned. It reserves no trash
        // destination, because that creates the trash folders.
        $trashPaths = $this->createMock(TrashPathProvider::class);
        $trashPaths->method('unavailableReason')->willReturn('');
        $trashPaths->expects(self::never())->method('getTrashFile');

        $result = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: true, dryRun: true, trashPaths: $trashPaths)
            ->processItem(new TaskRunFile(self::TWO_EP));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange, 'a forced dry run reports the would-split no-op');
    }

    /** An unavailable trash refuses the item with its own sentence before anything is read or cut. */
    public function testAnUnavailableTrashRefusesBeforeTheSplit(): void
    {
        $trashPaths = $this->createMock(TrashPathProvider::class);
        $trashPaths->method('unavailableReason')->willReturn('The trash folder does not exist: /gone.');
        $trashPaths->expects(self::never())->method('getTrashFile');

        $result = $this->task($this->mediainfoOk(3600.0), allowUnconfirmedCuts: true, dryRun: false, trashPaths: $trashPaths)
            ->processItem(new TaskRunFile(self::TWO_EP));

        self::assertTrue($result->isFailure());
        self::assertSame('The trash is unavailable for the original file', \App\Tasks\Batch\Results\FileReport::failure($result)->summary);
        self::assertSame('The trash folder does not exist: /gone.', \App\Tasks\Batch\Results\FileReport::failure($result)->details[0]->text);
    }

    private function trashPaths(): TrashPathProvider
    {
        $provider = self::createStub(TrashPathProvider::class);
        $provider->method('getTrashFile')->willReturn(Result::successWithString('/archive/source.mkv.trashed'));
        return $provider;
    }
}

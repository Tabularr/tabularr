<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\FileStop;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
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

    /** A file named for two episodes, which exists so the searches for a break run on it. */
    private string $twoEpisodes;

    /** The folder of the files the tests name, which is deleted after each test. */
    private string $season;

    /** The split's part writer, or null for one that writes every part. */
    private ?\App\MediaProcessing\Splitting\SplitPartWriter $partWriter = null;

    protected function setUp(): void
    {
        $this->season = $this->createTemporaryDirectory('split-multi-episode');
        $this->twoEpisodes = $this->season . '/Show S01E01-E02 Both Titles.mkv';
        file_put_contents($this->twoEpisodes, 'video');
    }

    /** What the row of a file of two episodes says a person can do when no break was found. */
    private const string WAYS_TO_CUT = 'Set the cut yourself with ' . NameMark::OPEN . 'Choose Where to Cut' . NameMark::CLOSE . ', or run the task again with ' . NameMark::OPEN . 'Split Evenly When No Break Is Found' . NameMark::CLOSE . ' on to split the file in half.';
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
            'single' => '/private/Show/Show S01E01.mkv', 'no episodes' => self::SINGLE, default => $this->twoEpisodes,
        };
        $info = $case === 'probe failure' ? Result::commandFailure('tool output /private/file') : $this->mediainfoOk($case === 'duration' ? 0.0 : 3600.0);
        $result = $this->task($info, splitEvenly: $case !== 'review', dryRun: $case !== 'cut failure', resolver: $resolver)->processItem($file ?? new TaskRunFile($path));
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
            // No break is found and Split Evenly When No Break Is Found is off, so the file is left as it is.
            self::assertTrue($outcome->isSkipped());
            self::assertSame('No break between the episodes was found near 30:00, so the file is not split', $outcome->report?->summary);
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
            self::assertSame('Cut at 30:00, at half of the file\'s length.', $outcome->report->details[0]->text);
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
    private function task(Result $mediainfo, bool $splitEvenly, bool $dryRun, ?TrashPathProvider $trashPaths = null, ?\App\MediaProcessing\Splitting\SplitEpisodeResolver $resolver = null, ?CommandRunner $ffmpeg = null, array $options = [], ?\App\MediaProcessing\Splitting\FaintCutDetector $faint = null, ?\App\MediaProcessing\Splitting\SeriesEpisodeLength $series = null, ?\App\MediaProcessing\Pipeline\Processors\FfprobeClient $ffprobe = null, ?CommandRunner $splitRunner = null, ?\App\MediaProcessing\Splitting\ExactCutter $exactCutter = null): SplitMultiEpisodeFile
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $config->method('getTrashDir')->willReturn('');
        $masterOptions->method('isDebug')->willReturn(false);
        $masterOptions->method('isDryRun')->willReturn($dryRun);

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn($mediainfo);

        $resultHandler = self::createStub(ResultHandler::class);
        $logger = self::createStub(LoggerInterface::class);

        // Without one of its own, a test's FFmpeg reads the file and finds no black screen.
        $findsNothing = self::createStub(CommandRunner::class);
        $findsNothing->method('run')->willReturn(Result::success());
        $findsNothing->method('output')->willReturn('');
        // The split itself fails unless the test gives an FFmpeg for it.
        $fails = self::createStub(CommandRunner::class);
        $fails->method('run')->willReturn(Result::commandFailure('No FFmpeg splits in this test.'));
        $detector = new BlackScreenDetector($ffmpeg ?? $findsNothing, $resultHandler, $logger, ToolPaths::offPath());
        $splitter = new MediaSplitter(
            new SplitSegmentNamer(),
            $splitRunner ?? $fails,
            $resultHandler,
            $logger,
            ToolPaths::offPath(),
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused/.tmp/source.mkv'),
            namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
            partWriter: $this->partWriter ?? \Tests\Support\SplitPartWriterFactory::plain(),
            exactCutter: $exactCutter ?? \Tests\Support\ExactCutterFactory::unread(),
            trackProperties: \Tests\Support\TrackPropertiesFactory::none(),
            partLines: \Tests\Support\KeyframePartLinesFactory::none(),
            leadingPictures: $this->leadingPictures ?? \Tests\Support\LeadingPicturesFactory::none(),
        );

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options + [SplitMultiEpisodeFile::SPLIT_EVENLY => $splitEvenly]);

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
            $exactCutter ?? \Tests\Support\ExactCutterFactory::unread(),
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
        $probe->method('videoTiming')->willReturn(Result::successWithArray(['start' => 0.0, 'fileStart' => 0.0, 'frame' => 0.04]));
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

        $left = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true, resolver: $resolver)->processItem($file());
        self::assertTrue($left->isSuccess());
        self::assertFalse($left->getValue()->wouldChange);
        self::assertSame('The name has no multi-episode format, such as S01E01-E02', $left->getValue()->report?->summary);

        $split = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true, resolver: $resolver, options: [SplitMultiEpisodeFile::ONLY_MULTI_EPISODE_NAMES => false])->processItem($file());
        self::assertTrue($split->isSuccess());
        self::assertSame('Would split into 2 parts', $split->getValue()->report?->summary);
    }

    public function testNonMultiEpisodeFilenameIsARealNoOp(): void
    {
        $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: false, dryRun: false)
            ->processItem(new TaskRunFile(self::SINGLE));

        self::assertTrue($result->isSuccess(), 'a non-multi-episode file is nothing to split');
        self::assertFalse($result->getValue()->wouldChange, 'this is a real skip, not the dry-run gate');
    }

    public function testMediaInfoFailureIsPropagated(): void
    {
        $result = $this->task(Result::commandFailure('mediainfo unavailable'), splitEvenly: false, dryRun: false)
            ->processItem(new TaskRunFile($this->twoEpisodes));

        self::assertTrue($result->isFailure(), 'a mediainfo failure must not be swallowed');
    }

    public function testZeroDurationIsAnInvalidMetadataFailure(): void
    {
        $result = $this->task($this->mediainfoOk(0.0), splitEvenly: false, dryRun: false)
            ->processItem(new TaskRunFile($this->twoEpisodes));

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidMetadataFailure(), 'no positive duration cannot be split');
    }

    /**
     * A nearly black screen near the expected cut is a break, so the file is split there at the
     * task's defaults, and Split Evenly When No Break Is Found changes nothing about it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('onAndOff')]
    public function testAFileIsSplitAtANearlyBlackScreenWhateverTheOptionSays(bool $splitEvenly): void
    {
        [$ffmpeg, $faint] = $this->weakerSign(1850.0, 1850.4);

        $outcome = $this->task($this->mediainfoOk(3600.0), splitEvenly: $splitEvenly, dryRun: true, ffmpeg: $ffmpeg, faint: $faint)
            ->processItem(new TaskRunFile($this->twoEpisodes))->getValue();

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would split into 2 parts', $outcome->report?->summary);
        self::assertSame(
            ['Cut at 30:50, at a nearly black screen.'],
            array_map(static fn($detail) => $detail->text, $outcome->report->details),
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function onAndOff(): iterable
    {
        yield 'Split Evenly When No Break Is Found off' => [false];
        yield 'Split Evenly When No Break Is Found on' => [true];
    }

    /**
     * A file of three episodes in which one cut is found nowhere stays whole. Its row names the
     * time of that cut alone, and Choose Where to Cut opens on the found cut where it was found and
     * on the missing one at its even share.
     */
    public function testOneCutFoundNowhereLeavesAFileOfThreeEpisodesWhole(): void
    {
        // Only the second window, around 40:00, holds a nearly black screen, from 40:50 on.
        [$ffmpeg, $faint] = $this->weakerSign(2450.0, 2450.4);
        $file = new TaskRunFile($this->season . '/Show S01E01-E03 Three Titles.mkv');
        file_put_contents($file->getRealPath(), 'video');

        $outcome = $this->task($this->mediainfoOk(3600.0), splitEvenly: false, dryRun: true, ffmpeg: $ffmpeg, faint: $faint)->processItem($file)->getValue();

        self::assertTrue($outcome->isSkipped());
        self::assertSame('No break between the episodes was found near 20:00, so the file is not split', $outcome->report?->summary);
        self::assertSame(
            [NameMark::fromStars('Set the cuts yourself with *Choose Where to Cut*, or run the task again with *Split Evenly When No Break Is Found* on to put the missing cut at 20:00.')],
            array_map(static fn($detail) => $detail->text, $outcome->report->details),
        );
        self::assertSame([1200.0, 2450.2], $outcome->report->adjustment['cuts'] ?? null);
        self::assertSame([[2450.0, 2450.4]], $outcome->report->adjustment['faint'] ?? null);

        $even = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true, ffmpeg: $ffmpeg, faint: $faint)->processItem($file)->getValue();

        self::assertSame('Would split into 3 parts', $even->report?->summary);
        self::assertSame(
            ['Cut at 20:00, at an even share of the file\'s length, and at 40:50, at a nearly black screen.'],
            array_map(static fn($detail) => $detail->text, $even->report->details),
        );
    }

    /**
     * A missing cut whose even share lies within a minute of a found cut is not two cuts too close,
     * because only one was found, and an even split is not offered, because it would fail.
     */
    public function testAMissingCutBesideAFoundOneOffersOnlyChooseWhereToCut(): void
    {
        // Three episodes in 180 seconds: the first cut is at a nearly black screen at 1:05, and the
        // second is found nowhere, so it would fall at 2:00, which is 55 seconds later.
        [$ffmpeg, $faint] = $this->weakerSign(64.8, 65.2);
        $file = new TaskRunFile($this->season . '/Show S01E01-E03 Three Titles.mkv');
        file_put_contents($file->getRealPath(), 'video');

        $outcome = $this->task($this->mediainfoOk(180.0), splitEvenly: false, dryRun: true, ffmpeg: $ffmpeg, faint: $faint)->processItem($file)->getValue();

        self::assertSame('No break between the episodes was found near 2:00, so the file is not split', $outcome->report?->summary);
        self::assertSame([NameMark::fromStars('Set the cuts yourself with *Choose Where to Cut*.')], array_map(static fn($detail) => $detail->text, $outcome->report->details));
    }

    /**
     * A time limit or a Stop that ends one of the searches for a break, or a read they need, ends the
     * file with that as its cause, whatever Split Evenly When No Break Is Found says, because nobody
     * finished looking. A search that fails for a cause of its own goes on with what the others find.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('searches')]
    public function testASearchATimeLimitOrAStopEndedCutsNothing(string $ended): void
    {
        foreach ([RunStop::TimeLimit, RunStop::Stop, FileStop::TimeLimit, null] as $stop) {
            foreach ([true, false] as $splitEvenly) {
                $answer = static fn(string $search, Result $found): Result => $search === $ended
                    ? Result::commandFailure('The read failed')->withCause(WorkStops::mark(Result::commandFailure('The tool was ended'), $stop))
                    : $found;
                $probe = self::createStub(\App\MediaProcessing\Pipeline\Processors\FfprobeClient::class);
                $probe->method('videoTiming')->willReturn($answer('where the video starts', Result::successWithArray(['start' => 0.0, 'fileStart' => 0.0, 'frame' => 0.04])));
                $probe->method('chapterStarts')->willReturn($answer('the chapters', Result::successWithArray([])));
                // The first read finds the keyframe the search is sought to, and the second those near the cut.
                $reads = 0;
                $probe->method('keyframeTimes')->willReturnCallback(static function (string $path, float $from, float $to) use (&$reads, $answer): Result {
                    return $answer(++$reads === 1 ? 'the keyframe before the window' : 'the keyframes at the cut', Result::successWithArray(['times' => [ceil($from)], 'frame' => 0.04]));
                });
                $black = self::createStub(CommandRunner::class);
                $black->method('run')->willReturn($answer('the black screens', Result::success()));
                $black->method('output')->willReturn('');
                $weaker = self::createStub(CommandRunner::class);
                $weaker->method('run')->willReturn($answer('the nearly black screens', Result::success()));
                $weaker->method('output')->willReturn('');
                $faint = new \App\MediaProcessing\Splitting\FaintCutDetector($weaker, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath());

                $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: $splitEvenly, dryRun: true, ffmpeg: $black, faint: $faint, ffprobe: $probe)
                    ->processItem(new TaskRunFile($this->twoEpisodes));

                // Only a file that is split has the keyframes at its cuts read.
                $stopped = $stop !== null && ($splitEvenly || $ended !== 'the keyframes at the cut');
                self::assertSame($stopped, $result->isFailure(), ($stop->name ?? 'a cause of its own') . ($splitEvenly ? ', split evenly' : ''));
                self::assertSame($stopped ? $stop : null, $stopped ? WorkStops::in($result) : null);
                if (!$stopped) {
                    self::assertSame($splitEvenly ? 'Would split into 2 parts' : 'No break between the episodes was found near 30:00, so the file is not split', $result->getValue()->report?->summary);
                }
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function searches(): iterable
    {
        foreach (['where the video starts', 'the chapters', 'the keyframe before the window', 'the black screens', 'the nearly black screens', 'the keyframes at the cut'] as $search) {
            yield $search => [$search];
        }
    }

    /** A file left whole says first what the search could not look for, and last what the person can do. */
    public function testAFileLeftWholeSaysWhatTheSearchCouldNotLookFor(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::commandFailure('Conversion failed!'));
        $faint = new \App\MediaProcessing\Splitting\FaintCutDetector($runner, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath());

        $outcome = $this->task($this->mediainfoOk(3600.0), splitEvenly: false, dryRun: true, faint: $faint)
            ->processItem(new TaskRunFile($this->twoEpisodes))->getValue();

        self::assertTrue($outcome->isSkipped());
        self::assertNotNull($outcome->report);
        self::assertSame(
            ['Tabularr looked only for black screens and chapter marks, because the search for nearly black screens and scene changes failed. The log of this run says why.', self::WAYS_TO_CUT],
            array_map(static fn($detail) => $detail->text, $outcome->report->details),
        );
    }

    /**
     * An FFmpeg that finds one nearly black screen, for the searches whose window holds it.
     *
     * @return array{CommandRunner, \App\MediaProcessing\Splitting\FaintCutDetector}
     */
    private function weakerSign(float $start, float $end): array
    {
        $ffmpeg = self::createStub(CommandRunner::class);
        $output = '';
        $ffmpeg->method('output')->willReturnCallback(static function () use (&$output): string {
            return $output;
        });
        $ffmpeg->method('run')->willReturnCallback(static function (\App\Core\Process\CommandLine $command) use (&$output, $start, $end): Result {
            $argv = $command->argv();
            $from = (float) $argv[(int) array_search('-ss', $argv, true) + 1];
            $length = (float) $argv[(int) array_search('-t', $argv, true) + 1];
            $output = str_contains(implode(' ', $argv), 'scdet') && $from <= $start && $end <= $from + $length
                ? sprintf('[blackdetect @ 0x1] black_start:%s black_end:%s black_duration:%s', $start - $from, $end - $from, $end - $start)
                : '';

            return Result::success();
        });

        return [$ffmpeg, new \App\MediaProcessing\Splitting\FaintCutDetector($ffmpeg, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath())];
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
        $file = new TaskRunFile($this->twoEpisodes);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 7, 'media_entry_ids' => [1, 2]]);

        $outcome = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true, resolver: $resolver, series: \Tests\Support\SeriesEpisodeLengths::of(3500.0))
            ->processItem($file)->getValue();

        self::assertSame('Would split into 2 parts', $outcome->report?->summary);
        self::assertStringContainsString(
            'The file may hold only 1 episode, because it runs 1:00:00, while the 2 episodes in its name run 2:00:00 together.',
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
        // No break is found, so with Split Evenly When No Break Is Found on the cut is the exact
        // half, 1800, and the keyframe at 1797.52 is nearer than the one at 1805.
        $probe = \Tests\Support\FfprobeChaptersFactory::withKeyframes([], [1790.0, 1797.52, 1805.0]);

        $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: false, ffmpeg: $runner, ffprobe: $probe, splitRunner: $runner)
            ->processItem(new TaskRunFile($file));
        self::assertFalse($result->isSuccess(), 'The stand-in FFmpeg writes no parts, so the split fails after it ran.');

        $segments = array_values(array_filter($argv, static fn(array $args): bool => in_array('-segment_times', $args, true)));
        self::assertNotSame([], $segments, 'The split ran FFmpeg.');
        self::assertSame('1797.519', $segments[0][(int) array_search('-segment_times', $segments[0], true) + 1]);
    }

    /**
     * With Exact Cuts on, a cut is sent where it is, because its part starts there, and with it off,
     * or for a file Exact Cuts does not cut, at the keyframe nearest it.
     */
    public function testACutIsSentWhereItIsWithExactCutsAndAtTheNearestKeyframeWithout(): void
    {

        self::assertSame('1800', $this->sentCut([], self::exactCutterAt(1800.0, 1805.0)));
        self::assertSame('1797.519', $this->sentCut(['exact_cuts' => false], self::exactCutterAt(1800.0, 1805.0)));
        self::assertSame('1797.519', $this->sentCut([], \Tests\Support\ExactCutterFactory::refusing('because the video of this file is interlaced, which Exact Cuts does not re-encode')));
    }

    /**
     * The time the split sends FFmpeg for the cut of a file whose keyframes are at 1790, 1797.52, and 1805.
     *
     * @param array<string, mixed> $options
     */
    private function sentCut(array $options, \App\MediaProcessing\Splitting\ExactCutter $cutter): string
    {
        $folder = $this->createTemporaryDirectory('split-exact');
        $file = $folder . '/Show S01E01-E02 Both Titles.mkv';
        file_put_contents($file, 'video');
        $argv = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (\App\Core\Process\CommandLine $command) use (&$argv): Result {
            $argv[] = $command->argv();

            return Result::commandFailure('stand-in ffmpeg');
        });
        $runner->method('output')->willReturn('');
        $probe = \Tests\Support\FfprobeChaptersFactory::withKeyframes([], [1790.0, 1797.52, 1805.0]);
        $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: false, ffmpeg: $runner, options: $options, ffprobe: $probe, splitRunner: $runner, exactCutter: $cutter)
            ->processItem(new TaskRunFile($file));
        self::assertFalse($result->isSuccess(), 'The stand-in FFmpeg writes no parts, so the split fails after it ran.');
        $segments = array_values(array_filter($argv, static fn(array $args): bool => in_array('-segment_times', $args, true)));

        return $segments === [] ? '' : $segments[0][(int) array_search('-segment_times', $segments[0], true) + 1];
    }

    /** A read for the exact cuts that a time limit or a Stop ended ends the file, and nothing is cut on keyframes in its place. */
    public function testAnExactPlanThatAStopEndedStartsNoKeyframeCut(): void
    {
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::commandFailure('Not started')->withFailureReason(\App\Core\Models\RunStop::TimeLimit));

        self::assertSame('', $this->sentCut([], $cutter));
        $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true, exactCutter: $cutter)->processItem(new TaskRunFile($this->twoEpisodes));
        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\RunStop::TimeLimit, \App\Core\Models\WorkStops::in($result));
    }

    /** A dry run says how many seconds Exact Cuts would re-encode at each cut, and a file it does not cut says why. */
    public function testTheRowSaysWhatExactCutsReencodesAtEachCutOrWhyTheFileKeepsTheCutACopyMakes(): void
    {
        $details = fn(\App\MediaProcessing\Splitting\ExactCutter $cutter): array => array_map(
            static fn($detail): string => (string) $detail->text,
            $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true, exactCutter: $cutter)->processItem(new TaskRunFile($this->twoEpisodes))->getValue()->report->details ?? [],
        );

        self::assertSame(
            ['Cut at 30:00, at half of the file\'s length. ' . NameMark::of('Exact Cuts') . ' would re-encode 5 seconds at 30:00.0.'],
            $details(self::exactCutterAt(1800.0, 1805.0)),
        );
        self::assertSame(
            ['Cut at 30:00, at half of the file\'s length. Each part starts on a keyframe, because ' . NameMark::of('Exact Cuts') . ' re-encodes only H.264 and H.265 video, and the video of this file is VP9.'],
            $details(\Tests\Support\ExactCutterFactory::refusing('because ' . NameMark::of('Exact Cuts') . ' re-encodes only H.264 and H.265 video, and the video of this file is VP9')),
        );
    }

    private ?\App\MediaProcessing\Splitting\LeadingPictures $leadingPictures = null;

    /** A cut on a keyframe that loses frames says how many, and names Exact Cuts only where the option is off and can cut the file. */
    public function testTheRowSaysHowManyFramesACutOnAKeyframeLeavesOut(): void
    {
        $this->leadingPictures = \Tests\Support\LeadingPicturesFactory::finding([['keyframe' => 1800.4, 'lost' => [1800.24, 1800.28, 1800.32, 1800.36]]]);
        $row = fn(bool $exactCuts, \App\MediaProcessing\Splitting\ExactCutter $cutter): string => implode(' ', array_map(
            static fn($detail): string => (string) $detail->text,
            $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true, options: ['exact_cuts' => $exactCuts], exactCutter: $cutter)->processItem(new TaskRunFile($this->twoEpisodes))->getValue()->report->details ?? [],
        ));
        $lost = 'The parts would leave out about 4 frames before the cut at 30:00.4, because such a frame cannot be shown without the keyframe that starts the next part.';
        $refusal = 'because the video of this file is interlaced';

        self::assertStringEndsWith($lost . ' ' . NameMark::of('Exact Cuts') . ' keeps such frames.', $row(false, \Tests\Support\ExactCutterFactory::unread()));
        self::assertStringEndsWith($lost, $row(false, \Tests\Support\ExactCutterFactory::refusing($refusal)));
        self::assertStringEndsWith('Each part starts on a keyframe, ' . $refusal . '. ' . $lost, $row(true, \Tests\Support\ExactCutterFactory::refusing($refusal)));
        self::assertStringNotContainsString('leave out', $row(true, self::exactCutterAt(1800.0, 1805.0)));
    }

    /** A split that Exact Cuts could not cut, which the splitter cut as a copy, says so on its row. */
    public function testTheRowOfAnExactSplitThatFellBackToACopySaysSo(): void
    {
        $note = new \ReflectionMethod(SplitMultiEpisodeFile::class, 'exactNote');
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan([], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1800.0, 1801.2, 30, 1800.0, 0, 1796.0)]);
        $copied = [new \App\MediaProcessing\Splitting\SplitSegment('/a', '/a', 0.0, 1801.2), new \App\MediaProcessing\Splitting\SplitSegment('/b', '/b', 1801.2, 1798.8)];
        $exact = [new \App\MediaProcessing\Splitting\SplitSegment('/a', '/a', 0.0, 1800.0, 0.0), new \App\MediaProcessing\Splitting\SplitSegment('/b', '/b', 1800.0, 1800.0, 1.2)];

        self::assertSame(NameMark::of('Exact Cuts') . ' could not re-encode the video, so each part starts on the first keyframe at or after its cut. The log of this run says why.', $note->invoke(null, $plan, $copied));
        self::assertSame(NameMark::of('Exact Cuts') . ' re-encoded 1.2 seconds at 30:00.0.', $note->invoke(null, $plan, $exact));
        self::assertNull($note->invoke(null, null, $exact));
        // A cut on a keyframe that re-encoded nothing goes unsaid.
        $onKeyframe = new \App\MediaProcessing\Splitting\ExactCutPlan([], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1800.0, 1800.0, 0, 1800.0, 0, 1796.0)]);
        self::assertNull($note->invoke(null, $onKeyframe, $exact));
        // A file whose edit list hides its first frames has its first part re-encoded up to the first keyframe.
        $opened = new \App\MediaProcessing\Splitting\ExactCutPlan([], [], 0.0, 0.0, $plan->points, null, new \App\MediaProcessing\Splitting\ExactCutPoint(0.0, 3.52, 88, 0.0, 0, -1.28));
        self::assertSame(NameMark::of('Exact Cuts') . ' re-encoded 3.5 seconds at the start of the file and 1.2 seconds at 30:00.0.', $note->invoke(null, $opened, $exact));
    }

    /** An exact cutter that cuts any file at `$frame`, whose next keyframe is at `$keyframe`. */
    private static function exactCutterAt(float $frame, float $keyframe): \App\MediaProcessing\Splitting\ExactCutter
    {
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(
            ['codec_name' => 'h264'],
            [],
            0.0,
            0.0,
            [new \App\MediaProcessing\Splitting\ExactCutPoint($frame, $keyframe, (int) round(($keyframe - $frame) * 25), $frame, 0, $frame - 2.0)],
        )));
        $cutter->method('writePart')->willReturn(Result::commandFailure('No exact cut in this test.'));

        return $cutter;
    }

    /**
     * No break is found and Split Evenly When No Break Is Found is off, so the file is skipped,
     * unchanged, and the row says how to cut it.
     */
    public function testAFileWithNoBreakIsNotSplitWithTheOptionOff(): void
    {
        $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: false, dryRun: true)
            ->processItem(new TaskRunFile($this->twoEpisodes));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->wouldChange);
        self::assertSame('No break between the episodes was found near 30:00, so the file is not split', $outcome->report?->summary);
        self::assertSame([self::WAYS_TO_CUT], array_map(static fn($detail) => $detail->text, $outcome->report->details));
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

        $result = $this->task($this->mediainfoOk(27.0), splitEvenly: false, dryRun: true, ffmpeg: $ffmpeg)->processItem(new TaskRunFile($file));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        // A cut at a black screen near where it was expected leaves no doubt to report.
        self::assertSame([], array_map(static fn($detail): string => (string) $detail->text, $report->details));
        $at = array_search('-ss', $ranges[0], true);
        self::assertNotFalse($at);
        self::assertLessThan(13.5, (float) $ranges[0][$at + 1], 'The search starts before the exact half.');
    }

    public function testADryRunThatSplitsEvenlyReportsWouldSplit(): void
    {
        // Split Evenly When No Break Is Found gives the file its cuts with no break found, so the
        // decision reaches the dry run, which leaves the file alone and answers that it would
        // change. It reserves no trash destination, because that creates the trash folders.
        $trashPaths = $this->createMock(TrashPathProvider::class);
        $trashPaths->method('unavailableReason')->willReturn('');
        $trashPaths->expects(self::never())->method('getTrashFile');

        $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true, trashPaths: $trashPaths)
            ->processItem(new TaskRunFile($this->twoEpisodes));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange, 'the dry run reports that it would split the file');
    }

    /** An unavailable trash refuses the item with its own sentence before anything is read or cut. */
    public function testAnUnavailableTrashRefusesBeforeTheSplit(): void
    {
        $trashPaths = $this->createMock(TrashPathProvider::class);
        $trashPaths->method('unavailableReason')->willReturn('The trash folder does not exist: /gone.');
        $trashPaths->expects(self::never())->method('getTrashFile');

        $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: false, trashPaths: $trashPaths)
            ->processItem(new TaskRunFile($this->twoEpisodes));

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

    /** A dry run over a MOV whose parts would lose a language gives the reason the real run skips it with. */
    public function testADryRunOverAMovWhosePartsWouldLoseALanguageGivesTheReason(): void
    {
        $writer = self::createStub(\App\MediaProcessing\Splitting\SplitPartWriter::class);
        $writer->method('checkInADryRun')->willReturn(Result::invalidArgumentFailure(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::sentence('the language code "fil"'), \App\Core\Models\LogLevel::Info, \App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::NotHeld));
        $this->partWriter = $writer;

        $result = $this->task($this->mediainfoOk(3600.0), splitEvenly: true, dryRun: true)->processItem(new TaskRunFile($this->twoEpisodes));

        self::assertNotNull(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::in($result));
    }
}

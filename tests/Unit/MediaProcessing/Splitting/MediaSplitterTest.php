<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitOptions;
use App\MediaProcessing\Splitting\SplitPartWriter;
use App\MediaProcessing\Splitting\SplitSegment;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\MediaProcessing\Splitting\SplitSource;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FailsReads;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OutputTempPaths;
use Tests\Support\RecordingOutputTemps;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * The cut against a scripted ffmpeg that writes segments the way the segment muxer does:
 * every part lands in the output temp directory under its episode's temp name, and a cut
 * that cannot produce every part leaves nothing behind.
 */
final class MediaSplitterTest extends TestCase
{
    use FailsReads;
    use CreatesTemporaryDirectories;

    private const array EPISODES = [
        ['season' => 'S01', 'number' => 'E01', 'title' => 'Pilot', 'prefix' => 'Show - ', 'middle' => ' - ', 'releaseGroup' => ''],
        ['season' => 'S01', 'number' => 'E02', 'title' => 'Second', 'prefix' => 'Show - ', 'middle' => ' - ', 'releaseGroup' => ''],
    ];

    private string $dir;
    private string $tmp;

    /** The text of the part whose tracks a failed edit takes, or null. */
    private ?string $broken = null;

    private ?\App\MediaProcessing\Splitting\KeyframePartLines $partLines = null;

    /** @var list<string> The text of each part that was given what FFmpeg leaves out of a MOV. */
    private array $finished = [];

    /** What ended that edit, or null for a cause of its own. */
    private ?\App\Core\Models\WorkStop $stopped = null;

    /** @var list<array{string, string}> The source and the text of each part given its tracks' properties. */
    private array $restored = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('media-splitter');
        $this->tmp = $this->dir . '/.tmp';
        mkdir($this->tmp);
    }

    public function testEachEpisodeIsCutToATempFileWithItsStartAndLength(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');

        $result = $this->splitter($this->ffmpegWriting(2))->cut($source, [0.0, 1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var list<SplitSegment> $segments */
        $segments = $result->getValue();
        $namer = new SplitSegmentNamer();
        self::assertCount(2, $segments);
        self::assertSame($this->dir . '/' . $namer->epToString(self::EPISODES[0]) . '.mkv', $segments[0]->finalPath);
        self::assertSame($this->dir . '/' . $namer->epToString(self::EPISODES[1]) . '.mkv', $segments[1]->finalPath);
        self::assertSame([0.0, 1351.7], [$segments[0]->startSeconds, $segments[1]->startSeconds], 'with no segment list, starts are the cuts ffmpeg was given, to the thousandth');
        self::assertSame([1351.7, 1348.3], [$segments[0]->lengthSeconds, $segments[1]->lengthSeconds]);

        self::assertSame('segment 0', file_get_contents($segments[0]->tempPath));
        self::assertSame('segment 1', file_get_contents($segments[1]->tempPath));
        self::assertSame($this->tmp, dirname($segments[0]->tempPath));
        self::assertFileDoesNotExist($segments[0]->finalPath, 'nothing is installed by the cut');
        self::assertFileExists($source);
        self::assertSame([basename($segments[0]->tempPath), basename($segments[1]->tempPath)], $this->tmpFiles(), 'no muxer-named segment is left over');
    }

    /**
     * A split stopped while ffmpeg cuts is ended by a signal, so the names ffmpeg writes, the
     * segment list and each segment, are recorded as outputs of the source before it starts beside
     * the anchor name they are named after, which
     * the stop and the next run on the file remove, and each is given back once the cut is done.
     */
    public function testWhatFfmpegWritesIsRecordedForTheSourceUntilTheCutIsDone(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $temps = new RecordingOutputTemps($this->tmp);
        $whileCutting = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($temps, &$whileCutting): Result {
            $whileCutting = $temps->recordedFor();
            $argv = $command->argv();
            $template = (string) end($argv);
            for ($i = 0; $i < 2; $i++) {
                file_put_contents(str_replace('%03d', str_pad((string) $i, 3, '0', STR_PAD_LEFT), $template), 'segment ' . $i);
            }

            return Result::success();
        });

        $result = $this->splitterWith($runner, $temps)->cut($source, [0.0, 1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $written = array_map(static fn(string $path): string => basename($path), array_keys(array_filter($whileCutting, static fn(string $from): bool => $from === $source)));
        sort($written);
        self::assertSame([
            'Show - S01E01-E02.1.mkv',
            'Show - S01E01-E02.1_000.mkv.tabularr-part',
            'Show - S01E01-E02.1_001.mkv.tabularr-part',
            'Show - S01E01-E02.1_002.mkv.tabularr-part',
            'Show - S01E01-E02.1_segments.csv.tabularr-part',
        ], $written, 'Each part and the list wait under a name no server reads.');
        /** @var list<SplitSegment> $segments */
        $segments = $result->getValue();
        self::assertSame([$segments[0]->tempPath, $segments[1]->tempPath], array_keys($temps->recordedFor()), 'only the parts stay recorded');
    }

    public function testAFailedCutGivesBackEveryNameFfmpegWasToWrite(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $temps = new RecordingOutputTemps($this->tmp);

        $result = $this->splitterWith($this->ffmpegWriting(2, fails: true), $temps)->cut($source, [0.0, 1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isFailure());
        self::assertSame([], $temps->recordedFor());
        self::assertSame([], $this->tmpFiles());
    }

    /**
     * A stream copy starts a part on the keyframe after its cut, so each part takes its start
     * and end from the segment list rather than from the cut, and the list does not outlive
     * the cut.
     */
    public function testEachPartTakesItsStartAndEndFromTheSegmentList(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $runner = $this->ffmpegWriting(2, segmentList: [
            'Show - S01E01-E02_000.mkv,0.000000,1353.420000',
            '"Show, the - S01E01-E02_001.mkv",1353.420000,2700.040000',
        ]);

        $result = $this->splitter($runner)->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var list<SplitSegment> $segments */
        $segments = $result->getValue();
        self::assertSame([0.0, 1353.42], [$segments[0]->startSeconds, $segments[1]->startSeconds]);
        self::assertSame([1353.42, 1346.62], [$segments[0]->lengthSeconds, round($segments[1]->lengthSeconds, 2)]);
        self::assertSame([basename($segments[0]->tempPath), basename($segments[1]->tempPath)], $this->tmpFiles(), 'the segment list is deleted');
    }

    public function testAMissingSegmentDiscardsEveryPartAndSplitsNothing(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');

        $result = $this->splitter($this->ffmpegWriting(1))->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('ffmpeg wrote no segment for', $result->getMessage());
        self::assertSame([], $this->tmpFiles(), 'the part that was written is deleted too');
        self::assertFileExists($source);
    }

    public function testAFailedFfmpegLeavesNothingBehind(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');

        $result = $this->splitter($this->ffmpegWriting(1, fails: true))->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Splitting failed', $result->getMessage());
        self::assertSame([], $this->tmpFiles());
    }

    public function testAPercentSignInThePathReachesTheMuxerDoubled(): void
    {
        $source = $this->source('Show 100% - S01E01-E02.mkv');
        $template = null;

        $result = $this->splitter($this->ffmpegWriting(2, $template))->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsString($template);
        self::assertStringContainsString('Show 100%% - S01E01-E02', $template);
        self::assertCount(2, $this->tmpFiles());
    }

    public function testAMissingSourceIsNotCut(): void
    {
        $result = $this->splitter($this->ffmpegWriting(2))->cut($this->dir . '/absent.mkv', [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->tmpFiles());
    }

    public function testARefusedPartStartsNoCommandAndAllocatesNoTempFile(): void
    {
        $runner = self::createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $episodes = self::EPISODES;
        $episodes[1]['title'] = str_repeat('Title', 60);
        $source = $this->source('Show - S01E01-E02.mkv');
        $result = $this->splitter($runner, \Tests\Support\Config\FixedLongNameConfig::policy('refuse'))->cut($source, [100.0], $episodes, 200.0, new SplitOptions());
        self::assertTrue($result->isFailure());
        self::assertSame([], $this->tmpFiles());
        self::assertSame('original', file_get_contents($source));
    }

    public function testLongSplitPartNamesFitBeforeTheCommandRuns(): void
    {
        $episodes = self::EPISODES;
        $episodes[0]['title'] = str_repeat('Title', 60);
        $result = $this->splitter($this->ffmpegWriting(2))->cut($this->source('Show - S01E01-E02.mkv'), [100.0], $episodes, 200.0, new SplitOptions());
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $segments = $result->getValue();
        self::assertStringContainsString('...', $segments[0]->finalPath);
        self::assertStringContainsString('S01E01', $segments[0]->finalPath);
        self::assertLessThanOrEqual(245, strlen(basename($segments[0]->finalPath)));
        self::assertFileExists($segments[0]->tempPath);
        self::assertFileDoesNotExist($segments[0]->finalPath);
    }

    /** A part the second pass wrote is the episode's, and the muxer's own file goes. */
    public function testAPartWrittenAgainTakesThePlaceOfTheSegment(): void
    {
        $asked = [];
        $writer = $this->secondPass(static function (string $output, float $start, float $end) use (&$asked): Result {
            $asked[] = [$start, $end];
            file_put_contents($output, 'with its chapters');

            return Result::success();
        });

        $result = $this->splitter($this->ffmpegWriting(2), null, $writer)->cut($this->source('Show - S01E01-E02.mkv'), [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $segments = $result->getValue();
        self::assertSame([[0.0, 1351.7], [1351.7, 2700.0]], $asked);
        self::assertSame('with its chapters', file_get_contents($segments[1]->tempPath));
        self::assertSame([basename($segments[0]->tempPath), basename($segments[1]->tempPath)], $this->tmpFiles(), 'no muxer-named segment is left over');
    }

    public function testAPartThatCannotBeWrittenAgainSplitsNothing(): void
    {
        $writer = $this->secondPass(static function (string $output, float $start): Result {
            file_put_contents($output, 'half');

            return $start > 0.0 ? Result::commandFailure('ffmpeg exit 1') : Result::success();
        });
        $source = $this->source('Show - S01E01-E02.mkv');

        $result = $this->splitter($this->ffmpegWriting(2), null, $writer)->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->tmpFiles());
        self::assertFileExists($source);
    }

    /** A part of a MOV that must not be used leaves no part behind, and the source as it was. */
    public function testAPartThatCannotBeFinishedSplitsNothing(): void
    {
        $writer = self::createStub(SplitPartWriter::class);
        $writer->method('read')->willReturnCallback(static fn(string $path, float $seconds): Result => Result::successWithObject(new SplitSource($path, $seconds, [], [], [], 0, '0', true)));
        $writer->method('prepareCut')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $writer->method('finishPart')->willReturn(Result::commandFailure('The copy could not be finished'));
        $writer->method('streams')->willReturn(Result::successWithArray([]));
        $source = $this->source('Show - S01E01-E02.mov');

        $result = $this->splitter($this->ffmpegWriting(2), null, $writer)->cut($source, [70.719], self::EPISODES, 138.0, new SplitOptions());

        self::assertTrue($result->isFailure());
        self::assertSame('Splitting failed: The copy could not be finished', $result->getMessage());
        self::assertSame([], $this->tmpFiles());
        self::assertFileExists($source);
    }

    /** @param \Closure(string, float, float): Result<null> $writes */
    private function secondPass(\Closure $writes, float $videoStart = 0.0): SplitPartWriter
    {
        $writer = $this->createMock(SplitPartWriter::class);
        $writer->method('finishPart')->willReturn(Result::success());
        $writer->method('read')->willReturnCallback(
            static fn(string $path, float $seconds): Result => Result::successWithObject(new SplitSource($path, $seconds, [], [['start' => 0.0, 'title' => 'One']], [], 0, '0', false, videoStart: $videoStart)),
        );
        $writer->method('streams')->willReturn(Result::successWithArray([]));
        $writer->method('prepareCut')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $writer->method('writePart')->willReturnCallback(
            static fn(SplitSource $source, string $part, string $output, float $start, float $end): Result => $writes($output, $start, $end),
        );
        $writer->expects(self::once())->method('discard');

        return $writer;
    }

    private function source(string $name): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, 'original');

        return $path;
    }

    /** @return list<string> */
    private function tmpFiles(): array
    {
        $names = array_values(array_diff(scandir($this->tmp) ?: [], ['.', '..']));
        sort($names);

        return $names;
    }

    /**
     * A runner that writes `$count` segments to the command's output template, expanding it as
     * the segment muxer does, and records the template it was given.
     */
    /**
     * @param list<string> $segmentList the lines ffmpeg writes to `-segment_list`, none when empty
     */
    private function ffmpegWriting(int $count, ?string &$template = null, bool $fails = false, array $segmentList = []): CommandRunner
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(
            function (CommandLine $command) use ($count, &$template, $fails, $segmentList): Result {
                $argv = $command->argv();
                $template = (string) end($argv);
                $list = array_search('-segment_list', $argv, true);
                if ($segmentList !== [] && $list !== false) {
                    file_put_contents((string) $argv[$list + 1], implode("\n", $segmentList) . "\n");
                }
                for ($i = 0; $i < $count; $i++) {
                    $path = (string) preg_replace_callback(
                        '/%%|%03d/',
                        static fn(array $m): string => $m[0] === '%%' ? '%' : str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                        $template,
                    );
                    file_put_contents($path, 'segment ' . $i);
                }

                return $fails ? Result::commandFailure('ffmpeg exited 1') : Result::success();
            },
        );

        return $runner;
    }

    /** Notes each part whose tracks are given what the source's have. */
    private function properties(): \App\MediaProcessing\Pipeline\Services\MatroskaTrackProperties
    {
        $properties = self::createStub(\App\MediaProcessing\Pipeline\Services\MatroskaTrackProperties::class);
        $properties->method('restore')->willReturnCallback(function (string $source, string $copy): Result {
            $this->restored[] = [basename($source), (string) file_get_contents($copy)];

            return $this->broken === file_get_contents($copy)
                ? \App\Core\Models\WorkStops::mark(Result::fileSystemFailure('mkvpropedit left a copy without its tracks'), $this->stopped)
                : Result::success();
        });

        return $properties;
    }

    private function splitterWith(CommandRunner $runner, OutputTempPathProvider $temps, ?\App\MediaProcessing\Splitting\ExactCutter $exact = null): MediaSplitter
    {
        $logger = FileTransferFactory::silentLogger();

        return new MediaSplitter(
            new SplitSegmentNamer(),
            $runner,
            new ResultHandler($logger),
            $logger,
            ToolPaths::offPath(),
            FileTransferFactory::sameDevice(),
            $temps,
            namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
            partWriter: \Tests\Support\SplitPartWriterFactory::plain(),
            exactCutter: $exact ?? \Tests\Support\ExactCutterFactory::unread(),
            trackProperties: $this->properties(),
            partLines: $this->partLines ?? \Tests\Support\KeyframePartLinesFactory::none(),
            leadingPictures: $this->leadingPictures ?? \Tests\Support\LeadingPicturesFactory::none(),
        );
    }

    private function splitter(CommandRunner $runner, ?\App\Core\Files\LongNamePolicy $policy = null, ?SplitPartWriter $writer = null, ?\App\MediaProcessing\Splitting\ExactCutter $exact = null, ?SpyLogger $logger = null): MediaSplitter
    {
        $logger ??= FileTransferFactory::silentLogger();

        return new MediaSplitter(
            new SplitSegmentNamer(),
            $runner,
            new ResultHandler($logger),
            $logger,
            ToolPaths::offPath(),
            FileTransferFactory::sameDevice(),
            OutputTempPaths::under($this->tmp),
            namePolicy: $policy ?? \Tests\Support\Config\FixedLongNameConfig::policy(),
            partWriter: $writer ?? \Tests\Support\SplitPartWriterFactory::plain(),
            exactCutter: $exact ?? \Tests\Support\ExactCutterFactory::unread(),
            trackProperties: $this->properties(),
            partLines: $this->partLines ?? \Tests\Support\KeyframePartLinesFactory::none(),
            leadingPictures: $this->leadingPictures ?? \Tests\Support\LeadingPicturesFactory::none(),
        );
    }

    /**
     * With an exact plan each part is written by itself, from the pieces of its video and the source's
     * other tracks, and starts at its cut, with the seconds the cut before it re-encoded.
     */
    public function testAnExactSplitWritesEachPartByItselfAtItsCuts(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $written = [];
        $cutter = \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class), $written);
        $ran = 0;
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function () use (&$ran): Result {
            $ran++;

            return Result::success();
        });
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);

        $copied = [];
        $result = $this->splitter($runner, writer: \Tests\Support\SplitPartWriterFactory::plain($copied), exact: $cutter)->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $plan));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // The copy from one input is what stores a part's picture beside its sound, with or without chapters.
        self::assertSame(['part first', 'part 0'], $copied);
        $segments = $result->getValue();
        self::assertSame(['part first to 0', 'part 0 to end'], $written);
        self::assertSame(0, $ran, 'no segment muxer ran');
        self::assertSame([0.0, 1351.72], [$segments[0]->startSeconds, $segments[1]->startSeconds]);
        self::assertSame([1351.72, 1348.28], [$segments[0]->lengthSeconds, $segments[1]->lengthSeconds]);
        self::assertSame([0.0, 1.28], [$segments[0]->reencodedSeconds, $segments[1]->reencodedSeconds]);
        self::assertSame('part 0', file_get_contents($segments[1]->tempPath));
        // What a part was made from goes once it is written, and its tracks get what FFmpeg left out.
        self::assertSame([], glob($this->tmp . '/{,.}*-piece', GLOB_BRACE) ?: []);
        self::assertSame([['Show - S01E01-E02.mkv', 'part first'], ['Show - S01E01-E02.mkv', 'part 0']], $this->restored);
    }

    /** An exact split that fails is logged, and the file is cut as a copy cuts it, whose segments re-encoded nothing. */
    public function testAnExactSplitThatFailsIsCutAsACopyCutsIt(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('writePart')->willReturn(Result::commandFailure('Could not re-encode the video from the cut to the next keyframe'));
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);

        $result = $this->splitter($this->ffmpegWriting(2), exact: $cutter)->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $plan));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([null, null], array_map(static fn(SplitSegment $segment): ?float => $segment->reencodedSeconds, $result->getValue()));
        self::assertSame('segment 1', file_get_contents($result->getValue()[1]->tempPath));
    }

    /** An exact cut that a time limit or a Stop ended is no failure of Exact Cuts, so the split ends with it and no keyframe cut starts. */
    public function testAnExactSplitThatAStopEndedStartsNoKeyframeCut(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $stop = Result::commandFailure('Not started')->withFailureReason(\App\Core\Models\RunStop::Stop);
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('writePart')->willReturn(Result::commandFailure('Could not copy the video between the cuts')->withCause($stop));
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);
        $ran = 0;
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function () use (&$ran): Result {
            $ran++;

            return Result::success();
        });

        $result = $this->splitter($runner, exact: $cutter)->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $plan));

        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\RunStop::Stop, \App\Core\Models\WorkStops::in($result));
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertSame(0, $ran, 'no segment muxer ran');
        self::assertSame([], $this->tmpFiles());
    }

    /**
     * A time limit or a Stop that ends the edit of a part's tracks ends the split, whichever way it was
     * cut: no part is kept, the exact cut starts no keyframe cut, and the original stays as it was.
     */
    public function testASplitWhoseTrackEditAStopEndedKeepsNoPart(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);
        $this->stopped = \App\Core\Models\RunStop::TimeLimit;
        foreach (['part 0' => $plan, 'segment 1' => null] as $broken => $exact) {
            $this->broken = $broken;
            $cutter = \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class));

            $result = $this->splitter($this->ffmpegWriting(2), exact: $cutter)->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $exact));

            self::assertTrue($result->isFailure(), $broken);
            self::assertSame(\App\Core\Models\RunStop::TimeLimit, \App\Core\Models\WorkStops::in($result));
            self::assertSame([], $this->tmpFiles());
            self::assertSame('original', file_get_contents($source));
        }
    }

    /**
     * An exact cut that fails halfway leaves none of its working files, which are as large as a part's
     * video, and gives each name back before the keyframe cut starts.
     */
    public function testAnExactSplitThatFailsHalfwayLeavesNothingItWorkedWith(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('writePart')->willReturnCallback(static function (string $from, mixed $plan, ?int $start, ?int $end, array $streams, string $output, \App\MediaProcessing\Splitting\ExactCutFiles $files): Result {
            $files->record($output . '-copy');
            file_put_contents($output . '-copy', 'the copied video');

            return Result::commandFailure('Could not re-encode the video from the cut to the next keyframe');
        });
        $temps = new RecordingOutputTemps($this->tmp);
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);

        $result = $this->splitterWith($this->ffmpegWriting(2), $temps, $cutter)->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $plan));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], array_values(array_filter(scandir($this->tmp) ?: [], static fn(string $name): bool => str_ends_with($name, '-copy'))));
    }

    /**
     * The subtitles of a part are cut in the file's times and the part is listed in the video's, for a
     * video that starts after its sound, before it, hours from zero, and one that gives no start.
     */
    public function testEveryPartIsPlacedInItsFileAndInItsVideoWhereverTheVideoStarts(): void
    {
        $point = new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0);
        // The start of the video in the plan, and how far after the start of the file it is.
        foreach (['after its sound' => [0.521, 0.521], 'before its sound' => [0.0, 0.0], 'three hours in' => [10800.021, 0.021], 'not given' => [0.0, 0.0]] as $case => [$start, $late]) {
            $asked = [];
            $writer = $this->secondPass(static function (string $output, float $from, float $to) use (&$asked): Result {
                $asked[] = [round($from, 3), round($to, 3)];
                file_put_contents($output, 'part');

                return Result::success();
            }, $late);
            $cutter = \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class));
            $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], $start, $start - $late, [$point]);
            $segments = $this->splitter($this->ffmpegWriting(2), null, $writer, $cutter)->cut($this->source('Show - S01E01-E02.mkv'), [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $plan))->getValue();

            self::assertSame([[0.0, round(1351.72 + $late, 3)], [round(1351.72 + $late, 3), 2700.0]], $asked, $case);
            self::assertSame([0.0, 1351.72], [$segments[0]->startSeconds, $segments[1]->startSeconds], $case);
            self::assertSame(round(1351.72 + $late, 3), round($segments[1]->startInFile(), 3), $case);
        }
    }

    /** The last copy of a part is told whether an exact cut made it, because a transport stream's part then needs its first decoding times. */
    public function testTheLastCopyIsToldWhetherThePartIsOfAnExactCut(): void
    {
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'hevc'], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);
        foreach ([[$plan, [true, true]], [null, [false, false]]] as [$exact, $expected]) {
            $told = [];
            $writer = self::createStub(SplitPartWriter::class);
            $writer->method('finishPart')->willReturn(Result::success());
            $writer->method('read')->willReturnCallback(static fn(string $path, float $seconds): Result => Result::successWithObject(new SplitSource($path, $seconds, [], [['start' => 0.0, 'title' => 'One']], [], 0, '0', false)));
            $writer->method('streams')->willReturn(Result::successWithArray([]));
            $writer->method('prepareCut')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
            $writer->method('writePart')->willReturnCallback(static function (SplitSource $source, string $part, string $output, float $start, float $end, bool $exactly) use (&$told): Result {
                $told[] = $exactly;
                file_put_contents($output, 'part');

                return Result::success();
            });
            $cutter = \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class));

            self::assertTrue($this->splitter($this->ffmpegWriting(2), null, $writer, $cutter)->cut($this->source('Show - S01E01-E02.ts'), [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $exact))->isSuccess());
            self::assertSame($expected, $told);
        }
    }

    /** A part an edit of its tracks broke is not kept: an exact split goes on to the keyframe cut, and that one splits nothing. */
    public function testAPartWhoseTracksAnEditBrokeIsNotKept(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);
        $cutter = \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class));
        $this->broken = 'part 0';
        $exactly = $this->splitter($this->ffmpegWriting(2), exact: $cutter)->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $plan));

        self::assertTrue($exactly->isSuccess(), $exactly->getMessage());
        self::assertSame(['segment 0', 'segment 1'], array_map(static fn(SplitSegment $segment): string|false => file_get_contents($segment->tempPath), $exactly->getValue()));
        self::assertCount(2, $this->tmpFiles());

        $this->splitter($this->ffmpegWriting(2))->discard($exactly->getValue());
        $this->broken = 'segment 1';
        $onKeyframes = $this->splitter($this->ffmpegWriting(2))->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($onKeyframes->isFailure());
        self::assertSame([], $this->tmpFiles());
        self::assertSame('original', file_get_contents($source));
    }

    /**
     * A part an exact cut left half written stands under the name of a segment, so it goes before the
     * keyframe cut starts. Two cuts before one keyframe make the muxer write a segment fewer, and the
     * half part then took that segment's place while the original went to the trash.
     */
    public function testAHalfWrittenExactPartNeverStandsInForASegment(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('writePart')->willReturnCallback(static function (string $from, mixed $plan, ?int $start, ?int $end, array $streams, string $output): Result {
            file_put_contents($output, $start === null ? 'part 1' : 'half of part 2');

            return $start === null ? Result::success() : Result::commandFailure('No space left on device');
        });
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);

        $result = $this->splitter($this->ffmpegWriting(1), exact: $cutter)->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $plan));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('ffmpeg wrote no segment for', $result->getMessage());
        self::assertSame([], $this->tmpFiles());
        self::assertSame('original', file_get_contents($source));
    }

    /** A segment list that cannot be read answers no start times, with the reason in the log. */
    public function testASegmentListThatCannotBeReadIsLoggedWithTheReason(): void
    {
        $path = $this->createTemporaryDirectory('segment-list') . '/list.csv';
        $this->failReads($path, "a.mkv,0,10\n");
        $logger = new SpyLogger();
        $splitter = (new \ReflectionClass(MediaSplitter::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(MediaSplitter::class, 'logger'))->setValue($splitter, $logger);

        $parts = (new \ReflectionMethod(MediaSplitter::class, 'readSegmentList'))->invoke($splitter, $path);
        $this->letReadsThrough();

        self::assertSame([], $parts);
        self::assertStringContainsString(PathNormalizer::forDisplay($path) . ': Read of ', $logger->messagesAt(LogLevel::Warning)[0] ?? '');
    }

    /**
     * An MP4 whose edit list hides its first frames is cut in its own times, so the segment list and
     * the cuts count from its first picture and part 1 keeps an edit list that hides the frames. Every
     * other file is moved to start at zero.
     */
    public function testAFileThatHidesItsFirstFramesIsCutInItsOwnTimes(): void
    {
        foreach ([[true, 'disabled'], [false, 'make_zero']] as [$hides, $expected]) {
            $writer = self::createStub(SplitPartWriter::class);
            $writer->method('finishPart')->willReturn(Result::success());
            $writer->method('read')->willReturnCallback(
                static fn(string $path, float $seconds): Result => Result::successWithObject(new SplitSource($path, $seconds, [], [], [], 0, '0', true, $hides)),
            );
            $writer->method('prepareCut')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
            $writer->method('streams')->willReturn(Result::successWithArray([]));
            $ran = [];
            $runner = self::createStub(CommandRunner::class);
            $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$ran): Result {
                $ran = $command->argv();

                return Result::commandFailure('ffmpeg exited 1');
            });

            $result = $this->splitter($runner, writer: $writer)->cut($this->source('Show - S01E01-E02.mp4'), [70.719], self::EPISODES, 138.0, new SplitOptions());

            self::assertTrue($result->isFailure());
            self::assertSame($expected, $ran[array_search('-avoid_negative_ts', $ran, true) + 1] ?? null);
        }
    }

    /**
     * An exact split writes the video of one part at a time as pieces beside the parts, so it asks
     * room for its largest part on top of the source, and a split on keyframes asks for the source alone.
     */
    public function testAnExactSplitAsksRoomForItsLargestPartBesideTheSource(): void
    {
        $source = $this->dir . '/Show - S01E01-E02.mkv';
        file_put_contents($source, str_repeat('x', 1000));
        $point = new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0);
        $plans = [
            [new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [$point], places: [600]), 600],
            [new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [$point]), 1000],
            [\App\MediaProcessing\Splitting\ExactCutPlan::refused('because its video is interlaced'), 0],
            [null, 0],
        ];
        foreach ($plans as [$plan, $expected]) {
            $temps = new RecordingOutputTemps($this->tmp);
            $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
            $cutter->method('writePart')->willReturn(Result::commandFailure('stopped here'));
            $result = $this->splitterWith($this->ffmpegWriting(2, fails: true), $temps, $cutter)->cut($source, [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $plan));

            self::assertTrue($result->isFailure());
            self::assertSame($expected, $temps->pieceBytes[0]);
        }
    }

    /** The seconds re-encoded before the first keyframe of a file that hides its first frames are part 1's. */
    public function testTheFirstPartOfAnExactSplitCountsTheSecondsReencodedAtItsStart(): void
    {
        $cutter = \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class));
        $runner = self::createStub(CommandRunner::class);
        $point = new \App\MediaProcessing\Splitting\ExactCutPoint(68.92, 70.72, 45, 68.92, 0, 65.0);
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [$point], null, new \App\MediaProcessing\Splitting\ExactCutPoint(0.0, 3.52, 88, 0.0, 0, -1.28));

        $result = $this->splitter($runner, exact: $cutter)->cut($this->source('Show - S01E01-E02.mp4'), [68.92], self::EPISODES, 138.0, new SplitOptions(exact: $plan));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([3.52, 1.8], array_map(static fn(SplitSegment $segment): ?float => $segment->reencodedSeconds, $result->getValue()));
    }

    /**
     * In a file whose video starts half a second after its sound, a part's chapters and subtitles count
     * from the start of the file, half a second later than its cut, which counts from the start of the
     * video, whether the part was cut exactly or by a stream copy, whose segment list counts as they do.
     */
    public function testAPartOfAVideoThatStartsAfterItsSoundIsPlacedInTheFileAndInTheVideo(): void
    {
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.5, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.72, 1353.0, 32, 1351.72, 0, 1348.0)]);
        $exactly = \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class));
        $lists = ["part_000.mkv,0.000000,1352.220000\n", "part_001.mkv,1352.220000,2700.000000\n"];
        foreach (['exactly' => $plan, 'by a copy' => null] as $how => $exact) {
            foreach ($exact === null ? [$lists, []] : [[]] as $list) {
                $asked = [];
                $writer = $this->secondPass(static function (string $output, float $start, float $end) use (&$asked): Result {
                    $asked[] = [$start, $end];
                    file_put_contents($output, 'part');

                    return Result::success();
                }, 0.5);
                $result = $this->splitter($this->ffmpegWriting(2, segmentList: $list), null, $writer, $exactly)->cut($this->source('Show - S01E01-E02.mkv'), [1351.72], self::EPISODES, 2700.0, new SplitOptions(exact: $exact));

                self::assertTrue($result->isSuccess(), $result->getMessage());
                self::assertSame([[0.0, 1352.22], [1352.22, 2700.0]], $asked, $how);
                $segments = $result->getValue();
                self::assertSame([0.0, 1351.72], [$segments[0]->startSeconds, $segments[1]->startSeconds], $how);
                self::assertSame([1352.22, 1347.78], [$segments[0]->lengthSeconds, $segments[1]->lengthSeconds], $how);
                self::assertSame(1352.22, $segments[1]->startInFile(), $how);
            }
        }
    }

    /**
     * A part of a split on keyframes with a line across its cut is copied once more with its lines, and one without is
     * not. The lines come from the file the command that cuts wrote beside the parts, and where a part starts from the
     * keyframe it was found to start on. Nothing of them is left.
     */
    public function testOnlyAPartWithALineAcrossItsCutIsCopiedOnceMore(): void
    {
        $source = $this->source('Show - S01E01-E02.mkv');
        $asked = [];
        $this->partLines = $this->linesAcross([1], $asked);
        $copied = [];
        $commands = [];

        $result = $this->splitter($this->segmentsAndLines($commands), writer: $this->writerWithSubtitles($copied))->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['segment 1 with lines'], $copied);
        self::assertSame(['segment 0', 'segment 1 copied'], array_map(static fn(SplitSegment $segment): string => (string) file_get_contents($segment->tempPath), $result->getValue()));
        self::assertCount(1, $commands, 'one read of the file writes the parts and the lines');
        self::assertStringEndsWith('_lines.mkv.tabularr-part', (string) array_last($commands[0]));
        self::assertSame([[null, 1351.7], [1351.7, null]], $asked);
        self::assertSame(array_map(static fn(SplitSegment $segment): string => basename($segment->tempPath), $result->getValue()), $this->tmpFiles());
    }

    /** The subtitle files beside the parts are cut from the picture each part starts on, which is read only for a video that has such files. */
    public function testAPartWithASubtitleFileBesideItNamesThePictureItStartsOn(): void
    {
        $this->partLines = $this->createMock(\App\MediaProcessing\Splitting\KeyframePartLines::class);
        $this->partLines->method('mp4Text')->willReturn(Result::successWithArray([]));
        $this->partLines->expects(self::once())->method('starts')->willReturn(Result::successWithArray([null, 1351.7]));
        $this->partLines->expects(self::once())->method('pictureAt')->willReturn(Result::successWithFloat(0.08));
        $list = ["part_000.mkv,0.000000,1351.759000\n", "part_001.mkv,1351.759000,2700.000000\n"];
        $source = $this->source('Show - S01E01-E02.mkv');

        $beside = $this->splitter($this->ffmpegWriting(2, segmentList: $list))->cut($source, [1351.0], self::EPISODES, 2700.0, new SplitOptions(), ['.en.srt']);
        self::assertTrue($beside->isSuccess(), $beside->getMessage());
        [$first, $second] = $beside->getValue();
        $this->splitter($this->ffmpegWriting(2, segmentList: $list))->discard($beside->getValue());
        $alone = $this->splitter($this->ffmpegWriting(2, segmentList: $list))->cut($source, [1351.0], self::EPISODES, 2700.0, new SplitOptions());

        self::assertSame([0.0, 0.0], [$first->startInFile(), $first->pictureAt]);
        self::assertSame([1351.7, 0.08, 1351.759], [$second->startInFile(), $second->pictureAt, $second->startSeconds]);
        self::assertTrue($alone->isSuccess(), $alone->getMessage());
        self::assertSame(1351.759, $alone->getValue()[1]->startInFile());
    }

    private ?\App\MediaProcessing\Splitting\LeadingPictures $leadingPictures = null;

    /** FFmpeg moves an exact part of an MP4 so that no picture is decoded before zero, so it shows its first one 80 ms in, and the file beside it is told so. */
    public function testAnExactPartWithASubtitleFileBesideItNamesWhenItShowsItsFirstPicture(): void
    {
        $asked = [];
        $this->partLines = self::createStub(\App\MediaProcessing\Splitting\KeyframePartLines::class);
        $this->partLines->method('pictureAt')->willReturnCallback(static function (string $part) use (&$asked): Result {
            $asked[] = (string) file_get_contents($part);

            return Result::successWithFloat(0.083);
        });
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.5, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.2, 1353.0, 32, 1351.2, 0, 1348.0)]);
        $cut = fn(string ...$files): Result => $this->splitter($this->ffmpegWriting(2), null, $this->secondPass(static function (string $output): Result {
            file_put_contents($output, 'exact');

            return Result::success();
        }, 0.5), \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class)))->cut($this->source('Show - S01E01-E02.mp4'), [1351.2], self::EPISODES, 2700.0, new SplitOptions(exact: $plan), array_values($files));

        $beside = $cut('.en.srt');
        self::assertTrue($beside->isSuccess(), $beside->getMessage());
        self::assertSame([[0.5, 0.0], [1351.7, 0.083]], array_map(static fn(SplitSegment $segment): array => [$segment->startInFile(), $segment->pictureAt], $beside->getValue()));
        self::assertSame(['exact'], $asked);
        array_map(static fn(SplitSegment $segment): bool => unlink($segment->tempPath), $beside->getValue());
        self::assertSame([0.0, 0.0], array_map(static fn(SplitSegment $segment): float => $segment->pictureAt, $cut()->getValue()));
    }

    /** The pictures a part cannot show are left out of the cut, and the part says how many. */
    public function testAPartIsCutWithoutThePicturesItCannotShow(): void
    {
        $this->leadingPictures = \Tests\Support\LeadingPicturesFactory::finding([['keyframe' => 1351.7, 'lost' => [1351.62, 1351.66]]]);
        [$filters, $segments, $logger] = $this->cutWithLeadingPictures([null, 1351.7]);

        self::assertSame([["noise=drop='between(pts*tb\\,1351.618000\\,1351.622000)+between(pts*tb\\,1351.658000\\,1351.662000)'"]], $filters);
        self::assertSame([0, 2], array_map(static fn(SplitSegment $segment): int => $segment->lostBefore, $segments));
        self::assertSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
    }

    /** Left out before a keyframe no part starts on, they would leave a hole in a part, so the file is cut again with all of them. */
    public function testAPartThatStartsOnAnotherKeyframeKeepsEveryPicture(): void
    {
        $this->leadingPictures = \Tests\Support\LeadingPicturesFactory::finding([['keyframe' => 1351.7, 'lost' => [1351.62]]]);
        [$filters, $segments] = $this->cutWithLeadingPictures([null, 1349.7]);

        self::assertCount(2, $filters);
        self::assertSame([], $filters[1]);
        self::assertSame([0, 0], array_map(static fn(SplitSegment $segment): int => $segment->lostBefore, $segments));
    }

    /** An FFmpeg whose filter refuses the option cuts the file as before, and the log says what that leaves. */
    public function testAnFfmpegThatCannotLeaveAPictureOutCutsTheFileAsBefore(): void
    {
        $this->leadingPictures = \Tests\Support\LeadingPicturesFactory::finding([['keyframe' => 1351.7, 'lost' => [1351.62]]]);
        [$filters, $segments, $logger] = $this->cutWithLeadingPictures([null, 1351.7], refuses: true);

        self::assertCount(2, $filters);
        self::assertSame([], $filters[1]);
        self::assertSame([0, 0], array_map(static fn(SplitSegment $segment): int => $segment->lostBefore, $segments));
        self::assertStringContainsString('The first pictures of a part can be broken', implode("\n", $logger->messagesAt(\App\Core\Models\LogLevel::Warning)));
    }

    /**
     * @param list<float|null> $starts Where the parts are found to start.
     * @return array{list<list<string>>, list<SplitSegment>, SpyLogger} The filters of each cut, the parts, and the log.
     */
    private function cutWithLeadingPictures(array $starts, bool $refuses = false): array
    {
        $asked = [];
        $this->partLines = $this->linesAcross([], $asked, $starts);
        $filters = [];
        $writes = $this->ffmpegWriting(2, segmentList: ["part_000.mkv,0.000000,1351.759000\n", "part_001.mkv,1351.759000,2700.000000\n"]);
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$filters, $writes, $refuses): Result {
            $argv = $command->argv();
            $at = array_search('-bsf:v:0', $argv, true);
            $filters[] = $at === false ? [] : [$argv[$at + 1]];

            return $refuses && $at !== false ? Result::commandFailure('Option drop not found') : $writes->run($command);
        });
        $logger = new SpyLogger();
        $cut = $this->splitter($runner, logger: $logger)->cut($this->source('Show - S01E01-E02.mkv'), [1351.0], self::EPISODES, 2700.0, new SplitOptions());
        self::assertTrue($cut->isSuccess(), $cut->getMessage());

        return [$filters, $cut->getValue(), $logger];
    }

    /**
     * A later part of a MOV with a timecode is copied once more for its own, from the picture it starts on rather than
     * the time FFmpeg names, both ways of cutting. A copy that fails leaves a part without one, and the log says so.
     */
    public function testALaterPartOfAFileWithATimecodeIsToldThePictureItStartsOn(): void
    {
        $timecode = \App\MediaProcessing\Pipeline\Services\PartTimecode::of([
            ['codec_type' => 'video', 'avg_frame_rate' => '24/1'],
            ['codec_type' => 'data', 'codec_tag_string' => 'tmcd', 'avg_frame_rate' => '24/1', 'tags' => ['timecode' => '01:00:00:00']],
        ]);
        $list = ["part_000.mov,0.000000,1351.759000\n", "part_001.mov,1351.759000,2700.000000\n"];
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.5, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(1351.2, 1353.0, 32, 1351.2, 0, 1348.0)]);
        $source = $this->source('Show - S01E01-E02.mov');
        $run = function (?\App\MediaProcessing\Splitting\ExactCutPlan $exact, ?Result $fails, SpyLogger $logger) use ($timecode, &$list, &$source): array {
            $asked = [];
            $writer = self::createStub(SplitPartWriter::class);
            $writer->method('read')->willReturnCallback(static fn(string $path, float $seconds): Result => Result::successWithObject(new SplitSource($path, $seconds, [], [], [], 0, '0', true, videoStart: 0.5, timecode: $timecode)));
            $writer->method('prepareCut')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
            $writer->method('streams')->willReturn(Result::successWithArray([]));
            $writer->method('finishPart')->willReturn(Result::success());
            $writer->method('writePart')->willReturnCallback(static function (SplitSource $of, string $part, string $output, float $start, float $end, bool $exactly, mixed $lines, bool $isFinished, ?float $pictureAt) use (&$asked, $fails): Result {
                $asked[] = $pictureAt;
                file_put_contents($output, 'copied');

                return $fails ?? Result::success();
            });
            $asked2 = [];
            $this->partLines = $this->linesAcross([], $asked2);
            $cut = $this->splitter($this->ffmpegWriting(2, segmentList: $exact === null ? $list : []), null, $writer, $exact === null ? null : \Tests\Support\ExactCutterFactory::writesParts(self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class)), $logger)
                ->cut($source, [1351.2], self::EPISODES, 2700.0, new SplitOptions(exact: $exact));
            self::assertTrue($cut->isSuccess(), $cut->getMessage());
            $written = array_map(static fn(SplitSegment $segment): string => (string) file_get_contents($segment->tempPath), $cut->getValue());
            array_map(static fn(SplitSegment $segment): bool => unlink($segment->tempPath), $cut->getValue());

            return [$asked, $written];
        };

        self::assertSame([[1351.2], ['segment 0', 'copied']], $run(null, null, new SpyLogger()));
        self::assertSame([null, 1351.2], $run($plan, null, new SpyLogger())[0]);
        // FFmpeg copies none into an MP4, so its first part is copied once more too.
        $list = ["part_000.mp4,0.000000,1351.759000\n", "part_001.mp4,1351.759000,2700.000000\n"];
        $source = $this->source('Show - S01E01-E02.mp4');
        self::assertSame([[0.0, 1351.2], ['copied', 'copied']], $run(null, null, new SpyLogger()));
        self::assertSame([0.0, 1351.2], $run($plan, null, new SpyLogger())[0]);
        $source = $this->source('Show - S01E01-E02.mov');
        $logger = new SpyLogger();
        self::assertSame([[1351.2], ['segment 0', 'segment 1']], $run(null, Result::commandFailure('No space left on device'), $logger));
        self::assertStringContainsString('Part 2: It has no timecode, because the copy that adds one could not be written.', implode("\n", $logger->messagesAt(\App\Core\Models\LogLevel::Warning)));
    }

    /** A copy with the lines that fails leaves the split as it was before, and the log says so. A time limit or a Stop still ends the split. */
    public function testAPartWhoseLinesCannotBeWrittenIsKeptAsItWasCut(): void
    {
        $asked = $copied = $commands = [];
        $source = $this->source('Show - S01E01-E02.mkv');
        $this->partLines = $this->linesAcross([0, 1], $asked);
        $logger = new SpyLogger();

        $result = $this->splitter($this->segmentsAndLines($commands), writer: $this->writerWithSubtitles($copied, Result::commandFailure('No space left on device')), logger: $logger)->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['segment 0', 'segment 1'], array_map(static fn(SplitSegment $segment): string => (string) file_get_contents($segment->tempPath), $result->getValue()));
        $said = implode("\n", $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
        self::assertStringContainsString('Part 1: The subtitle lines that run across a cut could not be written, so each is whole in the part before the cut and missing from the part after it.', $said);
        self::assertStringContainsString('No space left on device', $said);
        self::assertSame(['segment 0', 'segment 1'], $this->finished, 'each part is given what a MOV lacks once, though it was copied twice');
        self::assertSame(array_map(static fn(SplitSegment $segment): string => basename($segment->tempPath), $result->getValue()), $this->tmpFiles());

        $this->splitter($this->segmentsAndLines($commands), writer: $this->writerWithSubtitles($copied))->discard($result->getValue());
        $stopped = $this->splitter($this->segmentsAndLines($commands), writer: $this->writerWithSubtitles($copied, Result::commandFailure('Not started')->withFailureReason(\App\Core\Models\RunStop::TimeLimit)))->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());
        self::assertSame(\App\Core\Models\RunStop::TimeLimit, \App\Core\Models\WorkStops::in($stopped));
        self::assertSame([], $this->tmpFiles());
    }

    /** Where the next part starts is where a part's lines end, so without it the part stays as it was cut rather than take every line to the end of the file. */
    public function testAPartWhoseEndIsNotKnownIsKeptAsItWasCut(): void
    {
        $asked = $copied = $commands = [];
        $this->partLines = $this->linesAcross([0, 1], $asked, [null, null]);
        $logger = new SpyLogger();

        $result = $this->splitter($this->segmentsAndLines($commands), writer: $this->writerWithSubtitles($copied), logger: $logger)->cut($this->source('Show - S01E01-E02.mkv'), [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[], []], [$asked, $copied]);
        self::assertSame(2, substr_count(implode("\n", $logger->messagesAt(\App\Core\Models\LogLevel::Warning)), 'Where the part starts or ends is not known'));
    }

    /** A command that cannot write the lines beside the parts, as on a disk with room for the parts alone, is run again without them. */
    public function testASplitThatCannotWriteTheLinesIsMadeWithoutThem(): void
    {
        $asked = $copied = $commands = [];
        $source = $this->source('Show - S01E01-E02.mkv');
        $this->partLines = $this->linesAcross([], $asked);

        $result = $this->splitter($this->segmentsAndLines($commands, linesFail: true), writer: $this->writerWithSubtitles($copied))->cut($source, [1351.7], self::EPISODES, 2700.0, new SplitOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(2, $commands);
        self::assertStringNotContainsString('_lines.mkv', implode(' ', $commands[1]));
        self::assertSame(array_map(static fn(SplitSegment $segment): string => basename($segment->tempPath), $result->getValue()), $this->tmpFiles());
    }

    /**
     * Lines across a cut of the parts at `$crossed`, each written to a file beside the part.
     *
     * @param list<int> $crossed
     * @param list<array{float|null, float|null}> $asked
     * @param list<float|null> $starts Where each part was found to start.
     */
    private function linesAcross(array $crossed, array &$asked, array $starts = [null, 1351.7]): \App\MediaProcessing\Splitting\KeyframePartLines
    {
        $lines = self::createStub(\App\MediaProcessing\Splitting\KeyframePartLines::class);
        $lines->method('mp4Text')->willReturn(Result::successWithArray([]));
        $lines->method('starts')->willReturn(Result::successWithArray($starts));
        $lines->method('ofPart')->willReturnCallback(static function (string $source, array $streams, ?string $path, array $text, string $part, ?float $from, ?float $to, \App\MediaProcessing\Splitting\ExactCutFiles $files) use ($crossed, &$asked): Result {
            $asked[] = [$from, $to];
            if (!in_array($from === null ? 0 : 1, $crossed, true)) {
                return Result::successWithNullableObject(null, \App\MediaProcessing\Splitting\SplitPartLines::class);
            }
            $files->record($part . '-its-lines');
            file_put_contents($part . '-its-lines', 'lines');

            return Result::successWithObject(new \App\MediaProcessing\Splitting\SplitPartLines([1 => ['path' => $part . '-its-lines', 'stream' => 0]], 0.0, 0.0, []));
        });

        return $lines;
    }

    /**
     * The command that cuts, which writes two segments and, last, the file of the lines.
     *
     * @param list<list<string>> $commands
     */
    private function segmentsAndLines(array &$commands, bool $linesFail = false): CommandRunner
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$commands, $linesFail): Result {
            $argv = $command->argv();
            $commands[] = $argv;
            foreach ($argv as $output) {
                if (str_ends_with($output, '_%03d.mkv.tabularr-part')) {
                    file_put_contents(str_replace('%03d', '000', $output), 'segment 0');
                    file_put_contents(str_replace('%03d', '001', $output), 'segment 1');
                } elseif (str_ends_with($output, '_lines.mkv.tabularr-part')) {
                    file_put_contents($output, 'lines');
                }
            }

            return $linesFail && str_ends_with((string) end($argv), '_lines.mkv.tabularr-part') ? Result::commandFailure('No space left on device') : Result::success();
        });

        return $runner;
    }

    /**
     * @param list<string> $copied The text of each part copied once more.
     * @param Result<mixed>|null $fails What each copy ends with, or null for one that is written.
     */
    private function writerWithSubtitles(array &$copied, ?Result $fails = null): SplitPartWriter
    {
        $writer = self::createStub(SplitPartWriter::class);
        $writer->method('read')->willReturnCallback(static fn(string $path, float $seconds): Result => Result::successWithObject(new \App\MediaProcessing\Splitting\SplitSource($path, $seconds, [], [], [], 0, '0', false)));
        $writer->method('prepareCut')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $writer->method('streams')->willReturn(Result::successWithArray([['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'subrip']]));
        $writer->method('finishPart')->willReturnCallback(function (\App\MediaProcessing\Splitting\SplitSource $source, string $part): Result {
            $this->finished[] = (string) file_get_contents($part);

            return Result::success();
        });
        $writer->method('writePart')->willReturnCallback(static function (\App\MediaProcessing\Splitting\SplitSource $source, string $part, string $output, float $start, float $end, bool $exactly, ?\App\MediaProcessing\Splitting\SplitPartLines $lines, bool $isFinished) use (&$copied, $fails): Result {
            self::assertTrue($isFinished);
            $copied[] = file_get_contents($part) . ($lines === null ? '' : ' with lines');
            file_put_contents($output, file_get_contents($part) . ' copied');

            return $fails ?? Result::success();
        });

        return $writer;
    }
}

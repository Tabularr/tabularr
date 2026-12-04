<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/**
 * The scratch file {@see FfmpegProcessor::isTruncated()} writes: where it goes, and that
 * nothing is left of it afterwards.
 *
 * The verdict requires a nonempty frame after a successful command. The housekeeping is also pinned here, and
 * it is pinned because the original spelling leaked a file per call. `tempnam()` creates
 * the file it names, so appending `.jpg` produced a path the cleanup knew and left an
 * unsuffixed sibling the cleanup had never heard of. The identical bug in the config
 * fixtures put 65,839 files in the system temp directory over seven weeks, and a Windows
 * prefix runs out of names at 65,535, after which the call costs 22 s and raises a notice.
 *
 * The exec stub therefore writes the file ffmpeg was pointed at. A cleanup assertion
 * against a probe no run ever created would pass on any implementation, the broken one
 * included.
 */
final class FfmpegProcessorTruncationProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A directory this test owns, standing in for the configured `temp_dir`. */
    private string $tempRoot;

    /** The per-process directory TempPathProvider derives from the root and the token. */
    private string $scratchDir;

    /** @var list<list<string>> Every argv handed to CommandRunner::run(), in order. */
    private array $argvs = [];

    private bool $execSucceeds = true;
    private string $execOutput = '';
    private ?string $frameBytes = 'jpeg bytes';
    private bool $programRan = true;
    private bool $timedOut = false;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('ffmpeg-trunc-probe') . '/ffmpeg-trunc-probe';
        $this->scratchDir = $this->tempRoot . '/scratch-probe';
        mkdir($this->tempRoot, 0777, true);
    }

    /** @return iterable<string, array{?string}> */
    public static function absentFrames(): iterable
    {
        yield 'missing frame' => [null];
        yield 'empty frame' => [''];
    }

    #[DataProvider('absentFrames')]
    public function testSuccessfulDecodeWithoutAFrameReportsLikelyTruncation(?string $frameBytes): void
    {
        $this->frameBytes = $frameBytes;
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
        self::assertStringContainsString('no probe frame', $result->getMessage());
        self::assertSame([], $this->leftovers());
    }

    public function testTheProbeFrameLandsInTheAppScratchDirectoryAndKeepsItsJpegSuffix(): void
    {
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'));

        self::assertFalse($result->isFailure(), $result->getMessage());
        $probe = $this->probePath();
        self::assertStringStartsWith($this->scratchDir . '/', $probe, 'not the system temp directory');
        // The command carries no `-f`, so this suffix is what tells ffmpeg the muxer.
        self::assertStringEndsWith('.jpg', $probe);
    }

    public function testTheProbeFrameIsGoneAfterAPassingCheck(): void
    {
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'));

        self::assertFalse($result->getValue(), 'a clean run reports the file intact');
        self::assertSame([], $this->leftovers(), 'the probe frame outlived the check');
    }

    /**
     * The shape the old spelling produced, asserted by name rather than by a count.
     *
     * The leaked file sits beside the one the check works with and shares its stem, so
     * globbing the probe path with its suffix removed is what sees it. Measured on both
     * platforms, because the name differs: POSIX keeps the whole prefix, while Windows
     * truncates it to three characters and left `C:/Windows/Temp/vid7E06.tmp` here.
     */
    public function testNoUnsuffixedCompanionIsLeftBesideTheProbeFrame(): void
    {
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'));

        self::assertFalse($result->isFailure(), $result->getMessage());
        $stem = substr($this->probePath(), 0, -strlen('.jpg'));
        self::assertSame([], glob($stem . '*') ?: [], 'a companion file shares the probe stem');
    }

    public function testAFrameWrittenPassesWhateverFfmpegPrints(): void
    {
        $this->execOutput = '[h264 @ 0x1] co located POCs unavailable';
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.ts'));

        self::assertFalse($result->getValue(), 'a decoder complaint is not a missing end');
    }

    public function testAFrameWrittenPassesWhenFfmpegStillExitsWithAnError(): void
    {
        $this->execSucceeds = false;
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        self::assertFalse($processor->isTruncated($this->taskRunFile('/media/movie.mkv'))->getValue());
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function runsThatReachNoVerdict(): iterable
    {
        yield 'FFmpeg could not start' => [false, false];
        yield 'the deadline stopped FFmpeg' => [true, true];
    }

    /** A check FFmpeg did not finish says nothing about the file, frame or no frame. */
    #[DataProvider('runsThatReachNoVerdict')]
    public function testARunFfmpegDidNotFinishIsAFailureRatherThanAVerdict(bool $programRan, bool $timedOut): void
    {
        $this->execSucceeds = false;
        $this->frameBytes = null;
        $this->programRan = $programRan;
        $this->timedOut = $timedOut;
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        self::assertTrue($processor->isTruncated($this->taskRunFile('/media/movie.mkv'))->isFailure());
    }

    public function testTheProbeFrameIsRemovedWhenTheCommandFails(): void
    {
        $this->execSucceeds = false;
        $this->frameBytes = null;
        $this->execOutput = 'Invalid data found when processing input';
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'));

        self::assertTrue($result->getValue(), 'a refused decode near the end reads as truncated');
        self::assertSame([], $this->leftovers(), 'the failure path skipped the cleanup');
    }

    /** Two checks in one process must not be able to collide on a name. */
    public function testEachCheckWritesToItsOwnPath(): void
    {
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $first = $processor->isTruncated($this->taskRunFile('/media/one.mkv'));
        $second = $processor->isTruncated($this->taskRunFile('/media/two.mkv'));

        self::assertFalse($first->isFailure(), $first->getMessage());
        self::assertFalse($second->isFailure(), $second->getMessage());
        self::assertCount(2, $this->argvs);
        self::assertNotSame($this->probePath(0), $this->probePath(1));
    }

    /**
     * A scratch directory that cannot be created is a failed check, never a verdict.
     *
     * A true from this method moves a file onto an operator's truncated list, so the one
     * thing it must not do is answer true because the app's own temp directory broke. A
     * file sitting where the per-process directory belongs is what makes `mkdir()` fail,
     * and the RuntimeException DirectoryMaker throws would otherwise leave the method past
     * every Result it returns.
     */
    public function testAnUnusableScratchDirectoryIsAFailureRatherThanATruncationVerdict(): void
    {
        file_put_contents($this->scratchDir, 'a file where the directory belongs');
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('probe frame', $result->getMessage());
        self::assertSame([], $this->argvs, 'ffmpeg must not run with nowhere to write');
    }

    /**
     * The subject, wired to a CommandRunner that behaves like ffmpeg: it writes the file
     * named by the last argv element, which is what `-y` points at.
     */
    private function processorWith(TempPathProvider $tempPaths): FfmpegProcessor
    {
        $exec = self::createStub(CommandRunner::class);
        $exec->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $argv = $command->argv();
            $this->argvs[] = $argv;
            if ($this->frameBytes !== null) {
                file_put_contents($argv[count($argv) - 1], $this->frameBytes);
            }

            return $this->execSucceeds ? Result::success() : Result::commandFailure('rc=1');
        });
        $exec->method('programRan')->willReturnCallback(fn(): bool => $this->programRan);
        $exec->method('timedOut')->willReturnCallback(fn(): bool => $this->timedOut);
        $exec->method('output')->willReturnCallback(fn(): string => $this->execOutput);
        $exec->method('returnCode')->willReturnCallback(fn(): int => $this->execSucceeds ? 0 : 1);

        $logger = self::createStub(LoggerInterface::class);

        return new FfmpegProcessor(
            $logger,
            new ResultHandler($logger),
            self::createStub(FileInstaller::class),
            self::createStub(OutputTempPathProvider::class),
            $tempPaths,
            $exec,
            self::createStub(SubtitleContainerAnalyzer::class),
            ToolPaths::offPath(),
            self::createStub(\App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier::class),
            streamCopy: \Tests\Support\Mp4StreamCopyFactory::unchanged(),
        );
    }

    /** The path `-y` named on the given run. */
    private function probePath(int $run = 0): string
    {
        self::assertArrayHasKey($run, $this->argvs, 'the command never reached CommandRunner');
        $argv = $this->argvs[$run];

        return $argv[count($argv) - 1];
    }

    /**
     * Every file left anywhere under the configured temp root.
     *
     * @return list<string>
     */
    private function leftovers(): array
    {
        $found = [];
        foreach (glob($this->tempRoot . '/*') ?: [] as $entry) {
            if (is_file($entry)) {
                $found[] = $entry;
                continue;
            }
            foreach (glob($entry . '/*') ?: [] as $nested) {
                $found[] = $nested;
            }
        }
        sort($found);

        return $found;
    }

    private function taskRunFile(string $realPath): TaskRunFile
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getRealPath')->willReturn($realPath);
        $item->method('getExtension')->willReturn('mkv');

        return $item;
    }

    public function testTheProbeSeeksTheRequestedDistanceFromTheEnd(): void
    {
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        self::assertFalse($processor->isTruncated($this->taskRunFile('/media/one.mkv'))->isFailure());
        self::assertFalse($processor->isTruncated($this->taskRunFile('/media/two.mkv'), 12.5)->isFailure());

        self::assertSame('-5', $this->argvs[0][array_search('-sseof', $this->argvs[0], true) + 1], 'five seconds by default');
        self::assertSame('-12.5', $this->argvs[1][array_search('-sseof', $this->argvs[1], true) + 1]);
    }

    /** @return iterable<string, array{float,string}> */
    public static function seekDistances(): iterable
    {
        yield 'millisecond rounding' => [12.3456, '-12.346'];
        yield 'minimum positive distance' => [0.01, '-0.1'];
        yield 'negative distance' => [-8.0, '-0.1'];
    }

    #[DataProvider('seekDistances')]
    public function testSeekDistanceIsPositiveAndRoundedToMilliseconds(float $distance, string $expected): void
    {
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'), $distance);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame($expected, $this->argvs[0][array_search('-sseof', $this->argvs[0], true) + 1]);
    }

    public function testWhitespaceDiagnosticsDoNotMarkAnExtractedFrameAsTruncated(): void
    {
        $this->execOutput = " \r\n\t ";
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame([], $this->leftovers());
    }

    public function testFailedDecodeWithoutAFrameReportsTruncation(): void
    {
        $this->execSucceeds = false;
        $this->frameBytes = null;
        $processor = $this->processorWith(TempPathProviderFactory::under($this->tempRoot, 'probe'));

        $result = $processor->isTruncated($this->taskRunFile('/media/movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
        self::assertSame([], $this->leftovers());
    }
}

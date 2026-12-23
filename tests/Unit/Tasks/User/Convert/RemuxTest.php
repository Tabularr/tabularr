<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Convert\Remux;
use DI\DependencyException;
use DI\NotFoundException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Direct unit tests for {@see Remux::processItem()}.
 *
 * Division of labor: {@see RemuxOptionsTest} owns the two tolerance knobs. Where the
 * accept/reject bar sits and that a per-run option moves it. This file owns the *shape* of
 * the run around those knobs, and its load-bearing claim is a safety one: the rebuilt file
 * is staged, never installed, until every check has passed. `setFinalize(false)` is what
 * makes the verification meaningful, and no rejection path may reach `finalize()`. An
 * installed bad remux has already overwritten the only good copy of the file.
 *
 * The task compares real `filesize()` values, so the source and the rebuilt output are real
 * files of known length in a temp directory. mkvmerge itself is stubbed: nothing is encoded
 * and no external tool is spawned.
 */
#[AllowMockObjectsWithoutExpectations]
final class RemuxTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $source;
    private string $tempOutput;

    private bool $dryRun = false;
    private bool $ignoreErrors = false;
    private int $delay = 0;

    /** @var MkvMergeProcessor&MockObject */
    private MkvMergeProcessor $mkvMergeProcessor;
    /** @var FfmpegProcessor&MockObject */
    private FfmpegProcessor $ffmpegProcessor;
    /** @var MkvMergeProvider&MockObject */
    private MkvMergeProvider $mkvMergeProvider;
    /** @var TaskRunFileFactory&Stub */
    private TaskRunFileFactory $taskRunFileFactory;
    /** @var MediaInfoService&Stub */
    private MediaInfoService $mediainfoService;
    /** @var Config&Stub */
    private Config $config;

    /** @var RunOptions&Stub */
    private RunOptions $masterOptions;
    private TaskRunOptions $runOptions;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('remux');
        $this->source = $this->tempDir . '/S01E01.mkv';
        $this->tempOutput = $this->tempDir . '/S01E01.tmp.mkv';

        $this->mkvMergeProcessor = $this->createMock(MkvMergeProcessor::class);
        $this->mkvMergeProcessor->method('getTempFile')->willReturn($this->tempOutput);
        $this->ffmpegProcessor = $this->createMock(FfmpegProcessor::class);
        $this->ffmpegProcessor->method('getTempFile')->willReturn($this->tempOutput);
        $this->mkvMergeProvider = $this->createMock(MkvMergeProvider::class);

        $this->taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $this->taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->tempOutput));
        // The fallback read finds nothing unless a test says otherwise, so a missing
        // mkvmerge duration stays missing.
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::invalidMetadataFailure('no mediainfo in this test'));

        $this->config = self::createStub(Config::class);
        $this->masterOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->masterOptions);
        $this->masterOptions->method('isDryRun')->willReturnCallback(fn(): bool => $this->dryRun);
        $this->masterOptions->method('isIgnoreErrors')->willReturnCallback(fn(): bool => $this->ignoreErrors);
        $this->masterOptions->method('getDelaySeconds')->willReturnCallback(fn(): int => $this->delay);

        $this->runOptions = new TaskRunOptions();

        // A source and a rebuilt output that are 1% apart. Comfortably inside every
        // default, so any rejection a test sees is the one it asked for.
        $this->writeFiles(10_000, 9_900);
    }

    private function writeFiles(int $sourceBytes, int $outputBytes): void
    {
        file_put_contents($this->source, str_repeat('x', $sourceBytes));
        file_put_contents($this->tempOutput, str_repeat('x', $outputBytes));
    }

    /**
 * mkvmerge reports container duration in NANOSECONDS. A null asks for metadata with no
 * duration at all. The shape a container mkvmerge could not read back.
 *
 * @return array<string, mixed>
 */
    private function metadata(?float $seconds): array
    {
        if ($seconds === null) {
            return ['container' => ['properties' => []]];
        }
        return ['container' => ['properties' => ['duration' => $seconds * 1_000_000_000]]];
    }

    /** Original first, then the rebuilt output. The order processItem() reads them in. */
    private function primeDurations(?float $originalSeconds, ?float $outputSeconds): void
    {
        $this->mkvMergeProvider->method('getMetadataResult')->willReturnOnConsecutiveCalls(
            \App\Core\Models\Result::successWithArray($this->metadata($originalSeconds)),
            \App\Core\Models\Result::successWithArray($this->metadata($outputSeconds)),
        );
    }

    private function task(): Remux
    {
        return new Remux(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new RemuxProcessorResolver($this->mkvMergeProcessor, $this->ffmpegProcessor),
            $this->mkvMergeProvider,
            $this->taskRunFileFactory,
            $this->runOptions,
            $this->mediainfoService,
        );
    }

    /** @return Result<ProcessOutcome> */
    private function process(): Result
    {
        return $this->task()->processItem(new TaskRunFile($this->source));
    }

    // the dry-run gate

    /**
 * A dry run returns before anything is claimed, spawned or probed. The assertion that
 * carries this is `isDryRunNoOp()`: `isNoOp()` alone is also true for a real no-op, so
 * on its own it would stay green even if the gate stopped being a dry-run gate.
 */
    public function testADryRunIsADryRunNoOpAndNeverStartsARemux(): void
    {
        $this->dryRun = true;
        $this->mkvMergeProcessor->expects($this->never())->method('remux');
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');
        $this->mkvMergeProvider->expects($this->never())->method('getMetadataResult');

        $result = $this->process();

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange, 'a dry run predicts the remux');
        self::assertSame('Would remux MKV', $result->getValue()->report?->summary);
    }

    // the staging contract

    /**
     * The remux must be told not to install its output. This task's size and duration
     * checks run against a staged temp file while the original is still on disk. Flip
     * this to `true` and every check below becomes a post-mortem on a file that has
     * already been overwritten.
 */
    public function testTheRemuxIsStagedNotInstalled(): void
    {
        $this->primeDurations(3600.0, 3600.0);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->method('finalize')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects($this->once())->method('setFinalize')->with(false);

        self::assertTrue($this->process()->isSuccess());
    }

    /** A time limit that ended the read of a duration says nothing of the file, so the failure names the stop. */
    #[DataProvider('durations')]
    public function testATimeLimitThatEndedTheReadOfADurationIsTheFilesStop(int $stoppedRead): void
    {
        $stop = Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit);
        $reads = 0;
        $this->mkvMergeProvider->method('getMetadataResult')->willReturnCallback(function () use ($stop, $stoppedRead, &$reads): Result {
            return ++$reads === $stoppedRead ? $stop : Result::successWithArray($this->metadata(3600.0));
        });
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn($stop);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        self::assertSame(RunStop::TimeLimit, WorkStops::in($this->process()));
    }

    /** @return iterable<string, array{int}> */
    public static function durations(): iterable
    {
        yield 'the original' => [1];
        yield 'the output' => [2];
    }

    /** The processor's run flags are the run's, not defaults latched inside the processor. */
    public function testProcessorFlagsComeFromTheRunConfig(): void
    {
        $this->ignoreErrors = true;
        $this->delay = 7;
        $this->primeDurations(3600.0, 3600.0);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->method('finalize')->willReturn(Result::success());

        $this->mkvMergeProcessor->expects($this->once())->method('setIsDryRun')->with(false);
        $this->mkvMergeProcessor->expects($this->once())->method('setIsIgnoreErrors')->with(true);

        self::assertTrue($this->process()->isSuccess());
    }

    // failures on the way in

    public function testARemuxFailureIsACommandFailureAndNothingIsProbedOrInstalled(): void
    {
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::commandFailure('mkvmerge exited 2'));
        $this->mkvMergeProvider->expects($this->never())->method('getMetadataResult');
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        $result = $this->process();

        self::assertTrue($result->isCommandFailure());
        self::assertSame('Could not remux the file', $result->getMessage());
        self::assertSame('mkvmerge exited 2', $result->getCause()?->getMessage());
    }

    /**
 * The temp file is turned into a TaskRunFile through the container-backed factory, whose
 * two PHP-DI exceptions are the one place this task catches rather than returns. They
 * must land as a dependency failure, not escape as an exception.
 *
 * @return iterable<string, array{\Throwable}>
 */
    public static function containerExceptions(): iterable
    {
        yield 'dependency' => [new DependencyException('circular reference')];
        yield 'not found' => [new NotFoundException('no entry TaskRunFile')];
    }

    #[DataProvider('containerExceptions')]
    public function testACreateItemContainerExceptionBecomesADependencyFailure(\Throwable $thrown): void
    {
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createTaskRunFile')->willThrowException($thrown);
        $this->taskRunFileFactory = $factory;
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        $result = $this->process();

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isSubtype(ResultSubtype::DependencyFailure));
        self::assertStringContainsString("Could not read the output file\n" . $thrown->getMessage(), $result->getMessage());
    }

    // verification: the file may not be installed unless it checks out

    /**
 * An unreadable original duration stops the run before the output is even probed.
 * There is nothing to compare against, so a second mkvmerge probe would be wasted, and
 * "no baseline" must never read as "matches".
 */
    public function testAnUnreadableOriginalDurationIsInvalidMetadataAndSkipsTheOutputProbe(): void
    {
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProvider->expects($this->once())->method('getMetadataResult')
            ->willReturn(\App\Core\Models\Result::successWithArray($this->metadata(null)));
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        $result = $this->process();

        self::assertTrue($result->isInvalidMetadataFailure());
        self::assertStringContainsString('Could not read the original duration', $result->getMessage());
    }

    public function testAnUnreadableOutputDurationIsInvalidMetadataAndIsNeverInstalled(): void
    {
        $this->primeDurations(3600.0, null);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        $result = $this->process();

        self::assertTrue($result->isInvalidMetadataFailure());
        self::assertStringContainsString('Could not read the output duration', $result->getMessage());
    }

    /**
 * The size gate reads the two REAL files. The source and whatever `getTempFile()`
 * names. And it sits ahead of the output probe: a file that already failed on size is
 * not worth a second mkvmerge call, and it is certainly not installed.
 */
    public function testASizeSwingIsRejectedBeforeTheOutputIsProbedAndIsNeverInstalled(): void
    {
        $this->writeFiles(10_000, 5_000);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        // Exactly one call: the original. The output is never reached.
        $this->mkvMergeProvider->expects($this->once())->method('getMetadataResult')
            ->willReturn(\App\Core\Models\Result::successWithArray($this->metadata(3600.0)));
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        $result = $this->process();

        self::assertTrue($result->isUnexpectedValueFailure());
        self::assertStringContainsString("The remuxed file's size differs by more than the limit", $result->getMessage());
    }

    public function testADurationDriftIsRejectedAndTheOriginalIsNeverReplaced(): void
    {
        $this->primeDurations(3600.0, 3590.0);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        $result = $this->process();

        self::assertTrue($result->isUnexpectedValueFailure());
        self::assertStringContainsString("The remuxed file's duration differs from the original", $result->getMessage());
    }

    /**
 * Durations arrive from mkvmerge in nanoseconds and are compared in SECONDS. 0.2s of
 * drift is inside the half-second default; the same pair left in nanoseconds is
 * 200,000,000 apart and would be rejected as a ten-year mismatch. Dropping the
 * conversion therefore fails every real remux rather than none of them.
 */
    public function testDurationsAreComparedInSecondsNotNanoseconds(): void
    {
        $this->primeDurations(3600.0, 3600.2);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        self::assertTrue($this->process()->isSuccess());
    }

    // the install, and what it reports

    public function testAFinalizeFailureIsACommandFailure(): void
    {
        $this->primeDurations(3600.0, 3600.0);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->method('finalize')->willReturn(Result::commandFailure('install failed'));

        $result = $this->process();

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('Could not install the remuxed file', $result->getMessage());
        self::assertSame('install failed', $result->getCause()?->getMessage());
    }

    /**
 * A verified, installed remux is the only path that reports a change. The counter the
 * run summary is built from.
 */
    public function testAVerifiedRemuxIsInstalledAndReportsAChange(): void
    {
        $this->primeDurations(3600.0, 3600.0);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects($this->once())->method('finalize')
            ->with($this->isInstanceOf(TaskRunFile::class))
            ->willReturn(Result::success());

        $result = $this->process();

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'an installed remux must report changed');
        self::assertTrue($outcome->needsUpdate, 'a changed file asks the media managers and servers to rescan');
        self::assertTrue($outcome->isEvaluated());
    }

    /**
 * The temp file left behind by a failed or rejected remux is the processor's to remove,
 * and the framework calls this hook for every item. So it must actually delegate.
 */
    public function testCleanupIsDelegatedToTheProcessor(): void
    {
        $this->mkvMergeProcessor->expects($this->once())->method('cleanup');
        $this->ffmpegProcessor->expects($this->once())->method('cleanup');

        $this->task()->processItemCleanup(new TaskRunFile($this->source));
    }

    // the container: a remux never converts

    /**
     * mkvmerge writes only Matroska, so an MP4 goes to FFmpeg, which keeps the container.
     * Routing it to mkvmerge would install an MKV the user never asked for.
     */
    public function testAnMp4IsRemuxedByFfmpegAndKeepsItsContainer(): void
    {
        $this->source = $this->tempDir . '/S01E01.mp4';
        $this->tempOutput = $this->tempDir . '/S01E01.tmp.mp4';
        $this->writeFiles(10_000, 9_900);
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->tempOutput));
        $this->taskRunFileFactory = $factory;
        $this->ffmpegProcessor = $this->createMock(FfmpegProcessor::class);
        $this->ffmpegProcessor->method('getTempFile')->willReturn($this->tempOutput);
        $this->primeDurations(3600.0, 3600.0);

        $this->mkvMergeProcessor->expects($this->never())->method('remux');
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');
        $this->ffmpegProcessor->expects($this->once())->method('setPreserveContainer')->with(true);
        $this->ffmpegProcessor->expects($this->once())->method('setForcedOutputContainer')->with(null);
        $this->ffmpegProcessor->expects($this->once())->method('setFinalize')->with(false);
        $this->ffmpegProcessor->expects($this->once())->method('remux')->willReturn(Result::success());
        $this->ffmpegProcessor->expects($this->once())->method('finalize')->willReturn(Result::success());

        self::assertTrue($this->process()->isSuccess());
    }

    /**
     * mkvmerge reports no duration for an MP4, so both durations come from MediaInfo. With
     * the fallback gone, every MP4 remux fails its duration check and nothing is installed.
     */
    public function testAnMp4IsVerifiedWithMediaInfoDurationsWhenMkvMergeHasNone(): void
    {
        $this->source = $this->tempDir . '/S01E01.mp4';
        $this->tempOutput = $this->tempDir . '/S01E01.tmp.mp4';
        $this->writeFiles(10_000, 9_900);
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->tempOutput));
        $this->taskRunFileFactory = $factory;
        $this->ffmpegProcessor = $this->createMock(FfmpegProcessor::class);
        $this->ffmpegProcessor->method('getTempFile')->willReturn($this->tempOutput);
        $this->ffmpegProcessor->method('remux')->willReturn(Result::success());
        $this->ffmpegProcessor->expects($this->once())->method('finalize')->willReturn(Result::success());
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray($this->metadata(null)));
        $mediainfo = $this->createMock(MediaInfoService::class);
        $mediainfo->expects($this->exactly(2))->method('getMediaInfoForPathInMemory')
            ->willReturnCallback(fn(string $path): Result => Result::successWithObject(new MediaInfoRecord(
                general: new MediaInfoGeneral(duration: $path === $this->source ? 6.04 : 6.0),
            )));
        $this->mediainfoService = $mediainfo;

        self::assertTrue($this->process()->isSuccess());
    }

    public function testAnMkvIsRemuxedByMkvMergeAndFfmpegIsNeverStarted(): void
    {
        $this->primeDurations(3600.0, 3600.0);
        $this->ffmpegProcessor->expects($this->never())->method('remux');
        $this->mkvMergeProcessor->expects($this->once())->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects($this->once())->method('finalize')->willReturn(Result::success());

        self::assertTrue($this->process()->isSuccess());
    }

    public function testVerificationAcceptsTheExactSizeAndDurationLimits(): void
    {
        $this->writeFiles(10_000, 9_000);
        $this->primeDurations(3600.0, 3599.5);
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());
        $result = $this->process();
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
    }

    public function testZeroFallbackDurationIsRejectedBeforeInstallation(): void
    {
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray($this->metadata(null)));
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 0.0))));
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $this->mkvMergeProcessor->expects(self::never())->method('finalize');
        self::assertTrue($this->process()->isInvalidMetadataFailure());
    }


    /** Remux predictions, changes and each rejection carry their own report. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $mode, string $summary): void
    {
        $this->dryRun = $mode === 'dry';
        $this->primeDurations($mode === 'source-duration' ? null : 3600, match ($mode) {
            'output-duration' => null, 'mismatch' => 3000, default => 3600,
        });
        if ($mode === 'size') {
            $this->writeFiles(10000, 5000);
        }
        if ($mode === 'factory') {
            $this->taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
            $this->taskRunFileFactory->method('createTaskRunFile')->willThrowException(new DependencyException('/tool/factory failure'));
        }
        $this->mkvMergeProcessor->method('remux')->willReturn($mode === 'remux' ? Result::commandFailure('/tool/remux failure') : Result::success());
        $this->mkvMergeProcessor->method('finalize')->willReturn($mode === 'install' ? Result::fileSystemFailure('/tool/install failure') : Result::success());
        $result = $this->process();
        if (!in_array($mode, ['changed', 'dry'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/tool', $report->summary);
            self::assertStringNotContainsString($this->tempDir, $report->summary);
            if (!in_array($mode, ['source-duration', 'output-duration'], true)) {
                self::assertNotEmpty($report->details);
            }
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertSame([true, $mode === 'changed', $mode === 'dry', false], [$outcome->isEvaluated(), $outcome->changed, $outcome->wouldChange, $outcome->matched]);
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame('text', $outcome->report->details[0]->kind);
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportCases(): iterable
    {
        foreach ([
            'changed' => 'Remuxed MKV', 'dry' => 'Would remux MKV',
            'remux' => 'Could not remux the file', 'factory' => 'Could not read the output file',
            'install' => 'Could not install the remuxed file',
            'source-duration' => 'Could not read the original duration',
            'output-duration' => 'Could not read the output duration',
            'size' => "The remuxed file's size differs by more than the limit",
            'mismatch' => "The remuxed file's duration differs from the original",
        ] as $mode => $summary) {
            yield $mode => [$mode, $summary];
        }
    }


    /**
     * A size that cannot be read fails the one file, and is never a file of no bytes: with both
     * gone, a comparison of nothing with nothing would install the output.
     *
     * @param list<string> $gone
     */
    #[DataProvider('filesThatAreGone')]
    public function testASizeThatCannotBeReadFailsTheFile(array $gone, string $message): void
    {
        $this->primeDurations(100.0, 100.0);
        $this->mkvMergeProcessor->method('remux')->willReturnCallback(function () use ($gone): Result {
            foreach ($gone as $file) {
                unlink($this->tempDir . '/' . $file);
            }

            return Result::success();
        });
        $this->mkvMergeProcessor->expects(self::never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getMessage());
        self::assertStringContainsString('stat failed', $result->getCause()?->getMessage() ?? '');
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function filesThatAreGone(): iterable
    {
        yield 'the output' => [['S01E01.tmp.mkv'], 'Could not check the size of the remuxed file'];
        yield 'the original' => [['S01E01.mkv'], 'Could not check the size of the original file'];
        yield 'both' => [['S01E01.mkv', 'S01E01.tmp.mkv'], 'Could not check the size of the remuxed file'];
    }
}

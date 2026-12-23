<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/**
 * The half of {@see FfmpegProcessor} that {@see FfmpegProcessorTest} deliberately keeps
 * out of reach: it turns `finalize` off and lets the post-exec "temp file exists" check
 * fail, so the install path, the container decision and the output guards never run.
 *
 * That is exactly where the flags live. This processor is a container singleton whose
 * `setIsDryRun` / `setPreserveContainer` / `setFinalize` / `setForcedOutputContainer`
 * survive from one job to the next; round 2 of the mutation audit held the *callers* that
 * set them, and the Infection baseline found nothing at all held the processor's own reading
 * of them. `finalize()` had no covering test, so not one of its lines produced a mutant.
 *
 * Commands are asserted as an argv array, not a rendered string: a `CommandLine` is an
 * argument vector, and a dropped `-map` or `-c copy` is a different ffmpeg invocation, not
 * a cosmetic difference in a log line.
 */
#[AllowMockObjectsWithoutExpectations]
final class FfmpegProcessorFinalizeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<list<string>> Every argv handed to CommandRunner::run(), in order. */
    private array $argvs = [];

    /** @var FileInstaller&MockObject */ private FileInstaller $installer;
    /** @var CommandRunner&Stub */ private CommandRunner $exec;
    /** @var SubtitleContainerAnalyzer&Stub */ private SubtitleContainerAnalyzer $analyzer;
    /** @var OutputTempPathProvider&MockObject */ private OutputTempPathProvider $tempPaths;

    private FfmpegProcessor $processor;
    private \App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier&MockObject $trackVerifier;

    /** @var list<int> */
    private array $pictures = [];

    private string $execOutput = '{"media":{"track":[]}}';

    /** The path OutputTempPathProvider hands out. Not created until a test says it landed. */
    private string $tempFile;

    private bool $execSucceeds = true;
    private bool $execTimesOut = false;
    private bool $execStops = false;

    protected function setUp(): void
    {
        $this->argvs = [];
        $this->tempFile = $this->createTemporaryDirectory('ffmpeg-finalize') . '/ffmpeg-finalize.mkv';

        $this->exec = self::createStub(CommandRunner::class);
        $this->exec->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->argvs[] = $command->argv();
            if ($this->execTimesOut) {
                return Result::commandFailure('Timed out.');
            }
            if ($this->execStops) {
                return Result::noOp('Command stopped by its caller.');
            }
            return $this->execSucceeds ? Result::success() : Result::commandFailure('rc=1');
        });
        $this->exec->method('output')->willReturnCallback(fn(): string => $this->execOutput);
        $this->exec->method('returnCode')->willReturnCallback(fn(): int => $this->execTimesOut ? 124 : 1);
        $this->exec->method('timedOut')->willReturnCallback(fn(): bool => $this->execTimesOut);

        $this->tempPaths = self::createMock(OutputTempPathProvider::class);
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->tempFile));

        $this->installer = $this->createMock(FileInstaller::class);
        $this->installer->method('planNewVersionPath')->willReturn(Result::success());
        $this->analyzer = self::createStub(SubtitleContainerAnalyzer::class);
        $this->analyzer->method('planMp4SubtitleMapping')->willReturn(['includeIndexes' => [], 'skipped' => []]);

        $this->trackVerifier = self::createMock(\App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier::class);
        $this->trackVerifier->method('attachedPictures')->willReturnCallback(fn(): Result => Result::successWithArray($this->pictures));
        $this->processor = $this->processor(\Tests\Support\Mp4StreamCopyFactory::unchanged());
    }

    private function processor(\App\MediaProcessing\Pipeline\Services\Mp4StreamCopy $streamCopy): FfmpegProcessor
    {
        return new FfmpegProcessor(
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $this->installer,
            $this->tempPaths,
            TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')),
            $this->exec,
            $this->analyzer,
            ToolPaths::offPath(),
            $this->trackVerifier,
            streamCopy: $streamCopy,
        );
    }

    /**
     * A MOV that was left half written while Tabularr put into it what FFmpeg left out, as when a time
     * limit ends the work, is not installed, so the original stays.
     */
    public function testACopyThatCouldNotBeFinishedIsNotInstalled(): void
    {
        $this->theOutputLanded();
        $this->installer->expects(self::never())->method('installNewVersion');
        $processor = $this->processor(\Tests\Support\Mp4StreamCopyFactory::unchanged(Result::commandFailure('The copy could not be finished')));

        $result = $processor->applyTrackEdits($this->taskRunFile('/media/movie.mov', 'mov'), ['-map', '0:v']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The copy could not be finished', $result->getMessage());
    }

    /** ffmpeg produced a non-empty output file. The guard that gates finalize. */
    private function theOutputLanded(): void
    {
        file_put_contents($this->tempFile, 'some bytes');
    }

    /**
     * Put the processor in the state a task hands to `finalize()`: an operation ran
     * with `finalize` off and left a temp file behind, and the install is a separate
     * step. That is the real sequence. CleanTrackTitles, ConvertToMp4, RepairDurationMismatch
     * and FixIncompatibleAac all call `finalize()` on its own afterwards, and it is
     * the only way to reach the method, since `$tempFile` is a typed property no
     * constructor initializes.
     */
    private function givenAnOutputIsWaitingToBeInstalled(TaskRunFile $item): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        self::assertTrue(
            $this->processor->updateTrackTitles($item, [['streamType' => 'g', 'newTitle' => 'T']])->isSuccess(),
        );
        $this->processor->setFinalize(true);
    }

    /** @return TaskRunFile&Stub */
    private function taskRunFile(string $realPath, string $extension): TaskRunFile
    {
        /** @var TaskRunFile&Stub $item */
        $item = self::createStub(TaskRunFile::class);
        $item->method('getRealPath')->willReturn($realPath);
        $item->method('getExtension')->willReturn($extension);
        return $item;
    }

    private function installReturns(string $installedPath = '/media/movie [CMv1].mkv'): void
    {
        $this->installer->method('installNewVersion')->willReturn(
            Result::successWithObject(FileReplacement::make('/media/movie.mkv', $installedPath, '/trash/movie.mkv')),
        );
    }

    // finalize(): the container decision

    // `forcedExtension` is what reaches the install choke point, and it alone decides
    // the extension the library file ends up carrying.

    /**
     * @return iterable<string, array{bool, ?string, string, ?string}>
     *         preserveContainer, forcedOutputContainer, source extension, expected forced extension
     */
    public static function containerDecisions(): iterable
    {
        yield 'preserved container forces nothing'
            => [true, null, 'mp4', null];
        yield 'preserved container forces nothing on an mkv either'
            => [true, null, 'mkv', null];
        yield 'container not preserved forces mkv on a foreign container'
            => [false, null, 'mp4', 'mkv'];
        yield 'container not preserved forces nothing when the source is already mkv'
            => [false, null, 'mkv', null];
        yield 'a forced container wins over a preserved one'
            => [true, 'mp4', 'mkv', 'mp4'];
        yield 'a forced container wins over the mkv default'
            => [false, 'mp4', 'avi', 'mp4'];
        yield 'a forced container equal to the source forces nothing'
            => [false, 'mkv', 'mkv', null];
        yield 'a forced container equal to a non-mkv source forces nothing'
            => [true, 'mp4', 'mp4', null];
    }

    #[DataProvider('containerDecisions')]
    public function testFinalizeHandsTheInstallerTheForcedExtensionTheFlagsImply(
        bool    $preserveContainer,
        ?string $forcedContainer,
        string  $sourceExtension,
        ?string $expectedForcedExtension,
    ): void {
        $item = $this->taskRunFile('/media/movie.' . $sourceExtension, $sourceExtension);
        $this->givenAnOutputIsWaitingToBeInstalled($item);

        $this->processor->setPreserveContainer($preserveContainer);
        $this->processor->setForcedOutputContainer($forcedContainer);

        $this->installer->expects($this->once())
            ->method('installNewVersion')
            // The temp file the operation left behind is the one installed, and the
            // forced extension is the whole container decision.
            ->with($item, $this->tempFile, $expectedForcedExtension)
            ->willReturn(Result::successWithObject(
                FileReplacement::make('/media/movie.' . $sourceExtension, '/media/movie [CMv1].mkv', null),
            ));

        self::assertTrue($this->processor->finalize($item)->isSuccess());
    }

    public function testABlankForcedContainerIsTreatedAsNoneRatherThanAnEmptyExtension(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');
        $this->givenAnOutputIsWaitingToBeInstalled($item);

        $this->processor->setForcedOutputContainer('mp4');
        // Whitespace-only clears it. Otherwise a blank setting would force a file
        // extension of "".
        $this->processor->setForcedOutputContainer('   ');

        $this->installer->expects($this->once())
            ->method('installNewVersion')->with($item, self::anything(), null)
            ->willReturn(Result::successWithObject(FileReplacement::make('/a', '/a', null)));

        self::assertTrue($this->processor->finalize($item)->isSuccess());
    }

    public function testAForcedContainerIsLowerCasedBeforeItReachesTheInstaller(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');
        $this->givenAnOutputIsWaitingToBeInstalled($item);

        $this->processor->setForcedOutputContainer('MP4');

        $this->installer->expects($this->once())
            ->method('installNewVersion')->with($item, self::anything(), 'mp4')
            ->willReturn(Result::successWithObject(FileReplacement::make('/a', '/a', null)));

        self::assertTrue($this->processor->finalize($item)->isSuccess());
    }

    public function testFinalizeReturnsTheInstalledPathTheInstallerReports(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');
        $this->givenAnOutputIsWaitingToBeInstalled($item);
        $this->installReturns('/media/movie [CMv2].mkv');

        $result = $this->processor->finalize($item);

        self::assertTrue($result->isSuccess());
        // The caller needs the path the file actually landed at, not the temp file.
        self::assertSame('/media/movie [CMv2].mkv', $result->getValue());
    }

    public function testAFailedInstallFailsTheFinalizeAndCarriesItsReason(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');
        $this->givenAnOutputIsWaitingToBeInstalled($item);
        $this->installer->method('installNewVersion')->willReturn(
            Result::fileSystemFailure('trash_dir is not configured'),
        );

        $result = $this->processor->finalize($item);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('trash_dir', $result->getMessage());
    }

    // finalize=false leaves the temp file uninstalled

    public function testRemuxWithFinalizeOffNeverInstallsAndLeavesTheTempFile(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'));

        self::assertTrue($result->isSuccess());
        self::assertFileExists($this->tempFile);
    }

    public function testRemuxWithFinalizeOnInstallsTheTempFile(): void
    {
        $this->theOutputLanded();
        $this->installer->expects($this->once())
            ->method('installNewVersion')
            ->willReturn(Result::successWithObject(FileReplacement::make('/a', '/b', null)));

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isSuccess());
    }

    public function testTrackTitleUpdateWithFinalizeOffNeverInstalls(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->updateTrackTitles(
            $this->taskRunFile('/media/movie.mkv', 'mkv'),
            [['streamType' => 'a', 'streamIndex' => 0, 'newTitle' => 'English']],
        );

        self::assertTrue($result->isSuccess());
    }

    public function testTrackEditWithFinalizeOffNeverInstalls(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->applyTrackEdits($this->taskRunFile('/media/movie.mp4', 'mp4'), ['-map', '0:v']);

        self::assertTrue($result->isSuccess());
    }

    public function testDefaultMismatchPreservesTheOriginalBeforeInstallation(): void
    {
        $this->theOutputLanded();
        $expected = [['kind' => 'audio', 'default' => false]];
        $failure = Result::invalidMetadataFailure('Output default differs.');
        $this->trackVerifier->expects(self::once())->method('verify')->with($this->tempFile, $expected)->willReturn($failure);
        $this->installer->expects(self::never())->method('installNewVersion');
        $result = $this->processor->applyTrackEdits($this->taskRunFile('/media/movie.mp4', 'mp4'), ['-map', '0:a'], $expected);
        self::assertSame($failure, $result);
        self::assertFileExists($this->tempFile);
        $this->processor->cleanup();
        self::assertFileDoesNotExist($this->tempFile);
    }

    /**
     * Each command that writes a new file refuses one it could not read to its end, with Ignore
     * Errors as the exception.
     *
     * @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $run
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('commands')]
    public function testNoCommandKeepsASourceThatCouldNotBeReadToItsEnd(\Closure $run): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $this->execOutput = "[in#0/mov @ 0x1] Error during demuxing: Input/output error\n";
        $file = $this->taskRunFile('/media/movie.mp4', 'mp4');

        $result = $run($this->processor, $file);
        self::assertTrue($result->isFailure());
        self::assertSame("The source could not be read to its end\nError during demuxing: Input/output error", $result->getMessage());

        $this->processor->setIsIgnoreErrors(true);
        self::assertTrue($run($this->processor, $file)->isSuccess());
    }

    /** @return iterable<string, array{\Closure(FfmpegProcessor, TaskRunFile): Result<mixed>}> */
    public static function commands(): iterable
    {
        yield 'remux' => [static fn(FfmpegProcessor $ffmpeg, TaskRunFile $file): Result => $ffmpeg->remux($file)];
        yield 'track titles' => [static fn(FfmpegProcessor $ffmpeg, TaskRunFile $file): Result => $ffmpeg->updateTrackTitles($file, [['streamType' => 'a', 'streamIndex' => 1, 'newTitle' => 'x']])];
        yield 'AAC layout' => [static fn(FfmpegProcessor $ffmpeg, TaskRunFile $file): Result => $ffmpeg->fixAac6ChannelLayout($file, [])];
    }

    /** A repair keeps what could be read and says what could not. */
    public function testARepairSaysWhatItCouldNotRead(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $file = $this->taskRunFile('/media/movie.mp4', 'mp4');
        self::assertSame('', $this->processor->remux($file, isRepair: true)->getValue());
        self::assertSame('', $this->processor->trimToVideoDuration($file, 10.0, null)->getValue());

        $this->execOutput = "[in#0/mov @ 0x1] Error during demuxing: Input/output error\n";
        $unread = "The source could not be read to its end\nError during demuxing: Input/output error";
        self::assertSame($unread, $this->processor->remux($file, isRepair: true)->getValue());
        self::assertSame($unread, $this->processor->trimToVideoDuration($file, 10.0, null)->getValue());
    }

    /** FFmpeg ends with 0 when a read fails partway, and its output plays and is too short. */
    public function testASourceThatCouldNotBeReadToItsEndIsNotInstalled(): void
    {
        $this->theOutputLanded();
        $this->execOutput = "[in#0/mov @ 0x1] Error during demuxing: Input/output error\n";
        $this->trackVerifier->method('verify')->willReturn(Result::success());
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->applyTrackEdits($this->taskRunFile('/media/movie.mp4', 'mp4'), ['-map', '0:0'], [['kind' => 'video', 'default' => null]]);

        self::assertTrue($result->isFailure());
        self::assertSame("The source could not be read to its end\nError during demuxing: Input/output error", $result->getMessage());
    }

    /** MediaInfo lists no track for cover art, so no plan maps it, and ffmpeg drops what nothing maps. */
    public function testCoverArtIsMappedAfterTheTracks(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $this->pictures = [6];
        $this->trackVerifier->method('verify')->willReturn(Result::success());
        $result = $this->processor->applyTrackEdits($this->taskRunFile('/media/movie.mp4', 'mp4'), ['-map', '0:0', '-f', 'mp4'], [['kind' => 'video', 'default' => null]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $ran = implode(' ', $this->argvs[0] ?? []);
        self::assertStringContainsString('-map 0:0 -f mp4 -map 0:6', $ran);
        self::assertSame(2, substr_count($ran, '-map'));
    }

    public function testVerifiedDefaultsReachInstallation(): void
    {
        $this->theOutputLanded();
        $expected = [['kind' => 'audio', 'default' => true]];
        $this->trackVerifier->expects(self::once())->method('verify')->with($this->tempFile, $expected)->willReturn(Result::success());
        $this->installer->expects(self::once())->method('installNewVersion')->willReturn(Result::fileSystemFailure('Install was attempted.'));
        self::assertTrue($this->processor->applyTrackEdits($this->taskRunFile('/media/movie.mp4', 'mp4'), ['-map', '0:a'], $expected)->isFailure());
    }

    public function testTrimWithFinalizeOffNeverInstalls(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->trimToVideoDuration($this->taskRunFile('/media/movie.mkv', 'mkv'), 1234.5, $this->tempFile);

        self::assertTrue($result->isSuccess());
    }

    public function testAacFixWithFinalizeOffNeverInstalls(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/movie.mkv', 'mkv'), []);

        self::assertTrue($result->isSuccess());
    }

    public function testAacFixWithFinalizeOnInstallsTheTempFile(): void
    {
        $this->theOutputLanded();
        $this->installer->expects($this->once())
            ->method('installNewVersion')
            ->willReturn(Result::successWithObject(FileReplacement::make('/a', '/b', null)));

        self::assertTrue(
            $this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/movie.mkv', 'mkv'), [])->isSuccess(),
        );
    }

    public function testTrimWithFinalizeOnInstallsTheTempFile(): void
    {
        $this->theOutputLanded();
        $this->installer->expects($this->once())
            ->method('installNewVersion')
            ->willReturn(Result::successWithObject(FileReplacement::make('/a', '/b', null)));

        self::assertTrue(
            $this->processor->trimToVideoDuration($this->taskRunFile('/media/movie.mkv', 'mkv'), 42.0, $this->tempFile)->isSuccess(),
        );
    }

    // isDryRun stops EVERY write path, not only the first

    // Two of these had no dry-run guard at all before round 9. Both callers
    // (FixIncompatibleAac, RepairDurationMismatch) return before reaching them on a dry run, so
    // nothing on disk was harmed, but each one calls setIsDryRun() on this processor
    // first, and a processor that accepts the flag and then ignores it is a trap for
    // the next caller.

    public function testADryRunStopsRemuxBeforeFfmpegRuns(): void
    {
        $this->processor->setIsDryRun(true);

        $result = $this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'));

        self::assertTrue($result->isNoOp());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testADryRunStopsTrackTitleUpdatesBeforeFfmpegRuns(): void
    {
        $this->processor->setIsDryRun(true);

        $result = $this->processor->updateTrackTitles(
            $this->taskRunFile('/media/movie.mkv', 'mkv'),
            [['streamType' => 'a', 'streamIndex' => 0, 'newTitle' => 'English']],
        );

        self::assertTrue($result->isNoOp());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testADryRunStopsTrackEditsBeforeFfmpegRuns(): void
    {
        $this->processor->setIsDryRun(true);

        $result = $this->processor->applyTrackEdits($this->taskRunFile('/media/movie.mp4', 'mp4'), ['-map', '0:v']);

        self::assertTrue($result->isNoOp());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testADryRunStopsTheAacLayoutFixBeforeFfmpegRuns(): void
    {
        $this->processor->setIsDryRun(true);

        $result = $this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/movie.mkv', 'mkv'), []);

        self::assertTrue($result->isNoOp());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testADryRunStopsTrimmingBeforeFfmpegRuns(): void
    {
        $this->processor->setIsDryRun(true);

        $result = $this->processor->trimToVideoDuration($this->taskRunFile('/media/movie.mkv', 'mkv'), 60.0, null);

        self::assertTrue($result->isNoOp());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testADryRunNeverReachesTheInstallerOnAnyPath(): void
    {
        $this->processor->setIsDryRun(true);
        // A landed temp file from an earlier job: the dry run must not install it
        // either, which is the shape a leaked flag would produce.
        $this->theOutputLanded();
        $this->installer->expects($this->never())->method('installNewVersion');
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        self::assertTrue($this->processor->remux($item)->isNoOp());
        self::assertTrue($this->processor->updateTrackTitles($item, [['streamType' => 'g', 'newTitle' => 'T']])->isNoOp());
        self::assertTrue($this->processor->applyTrackEdits($item, ['-map', '0:v'])->isNoOp());
        self::assertTrue($this->processor->fixAac6ChannelLayout($item, [])->isNoOp());
        self::assertTrue($this->processor->trimToVideoDuration($item, 1.0, null)->isNoOp());

        self::assertSame([], $this->argvs);
    }

    // the output guard, both ways

    public function testAnEmptyOutputFileFailsEvenWhenFfmpegReportedSuccess(): void
    {
        file_put_contents($this->tempFile, '');
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('empty', $result->getMessage());
    }

    public function testAMissingOutputFileFailsEvenWhenFfmpegReportedSuccess(): void
    {
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'));

        self::assertTrue($result->isFailure());
    }

    public function testAnEmptyTrimOutputIsAFileSystemFailure(): void
    {
        file_put_contents($this->tempFile, '');
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->trimToVideoDuration($this->taskRunFile('/media/movie.mkv', 'mkv'), 10.0, $this->tempFile);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isFileSystemFailure());
    }

    public function testAnEmptyAacFixOutputIsAFileSystemFailure(): void
    {
        file_put_contents($this->tempFile, '');
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->fixAac6ChannelLayout($this->taskRunFile('/media/movie.mkv', 'mkv'), []);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isFileSystemFailure());
    }

    public function testIgnoreErrorsLetsANonZeroExitProceedToTheOutputCheck(): void
    {
        $this->execSucceeds = false;
        $this->processor->setIsIgnoreErrors(true);
        $this->theOutputLanded();
        $this->installer->method('installNewVersion')->willReturn(
            Result::successWithObject(FileReplacement::make('/a', '/b', null)),
        );

        // ffmpeg said no; ignoreErrors says carry on, and the output file decides.
        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isSuccess());
    }

    public function testWithoutIgnoreErrorsANonZeroExitStopsBeforeTheInstaller(): void
    {
        $this->execSucceeds = false;
        $this->theOutputLanded();
        $this->installer->expects($this->never())->method('installNewVersion');

        $result = $this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('rc=1', $result->getMessage());
    }

    public function testIgnoreErrorsAlsoCoversTheTrimAndAacPaths(): void
    {
        $this->execSucceeds = false;
        $this->processor->setIsIgnoreErrors(true);
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        self::assertTrue($this->processor->trimToVideoDuration($item, 5.0, $this->tempFile)->isSuccess());
        self::assertTrue($this->processor->fixAac6ChannelLayout($item, [])->isSuccess());
    }

    /**
     * The `!ignoreErrors && failed` guard, on every operation that has one, in all
     * three states that distinguish it: the two flags agreeing, the flag rescuing a
     * failed exec, and, the case a negated guard gets wrong, the flag being ON while
     * ffmpeg SUCCEEDED, which must still be a success.
     *
     * @return iterable<string, array{\Closure(FfmpegProcessor, TaskRunFile): Result<mixed>, string}>
     */
    public static function operationsWithAnErrorGuard(): iterable
    {
        yield 'remux' => [
            static fn(FfmpegProcessor $p, TaskRunFile $i) => $p->remux($i),
            'Remuxing failed: rc=1',
        ];
        yield 'updateTrackTitles' => [
            static fn(FfmpegProcessor $p, TaskRunFile $i) => $p->updateTrackTitles(
                $i,
                [['streamType' => 'a', 'streamIndex' => 0, 'newTitle' => 'English']],
            ),
            'Track title update failed: rc=1',
        ];
        yield 'applyTrackEdits' => [
            static fn(FfmpegProcessor $p, TaskRunFile $i) => $p->applyTrackEdits($i, ['-map', '0:v']),
            'Track edit failed: rc=1',
        ];
        yield 'fixAac6ChannelLayout' => [
            static fn(FfmpegProcessor $p, TaskRunFile $i) => $p->fixAac6ChannelLayout($i, []),
            'AAC 6-channel layout fix failed: rc=1',
        ];
        yield 'trimToVideoDuration' => [
            static fn(FfmpegProcessor $p, TaskRunFile $i) => $p->trimToVideoDuration($i, 12.0, null),
            'Trimming failed: rc=1',
        ];
    }

    /** @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $operation */
    #[DataProvider('operationsWithAnErrorGuard')]
    public function testANonZeroExitFailsTheOperationUnlessErrorsAreIgnored(
        \Closure $operation,
        string   $expectedMessage,
    ): void {
        $this->execSucceeds = false;
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $failed = $operation($this->processor, $item);
        self::assertTrue($failed->isFailure());
        // Which step failed, and the code ffmpeg gave. A task surfaces this message
        // verbatim, and a code without the step (or a step without the code) is not
        // something an operator can act on.
        self::assertSame($expectedMessage, $failed->getMessage());

        $this->processor->setIsIgnoreErrors(true);
        self::assertTrue($operation($this->processor, $item)->isSuccess());
    }

    /**
     * @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $operation
     * @param string $expectedMessage unused here. The provider is shared
     */
    #[DataProvider('operationsWithAnErrorGuard')]
    public function testIgnoringErrorsDoesNotTurnASuccessfulExitIntoAFailure(
        \Closure $operation,
        string   $expectedMessage,
    ): void {
        // A guard negated wholesale reads as "ignoreErrors && ffmpeg succeeded", which
        // fails precisely the runs that went well.
        $this->processor->setIsIgnoreErrors(true);
        $this->processor->setFinalize(false);
        $this->theOutputLanded();

        self::assertTrue($operation($this->processor, $this->taskRunFile('/media/movie.mkv', 'mkv'))->isSuccess());
    }

    /**
     * @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $operation
     * @param string $expectedMessage unused here. The provider is shared
     */
    #[DataProvider('operationsWithAnErrorGuard')]
    public function testAnEmptyOutputFileFailsEveryOperationThatChecksForOne(
        \Closure $operation,
        string   $expectedMessage,
    ): void {
        // Zero bytes, not "missing": ffmpeg creates the output before it writes, so a
        // run that died mid-mux leaves an empty file behind and reports success.
        file_put_contents($this->tempFile, '');
        $this->processor->setFinalize(false);
        $this->installer->expects($this->never())->method('installNewVersion');

        self::assertTrue($operation($this->processor, $this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());
    }

    /** @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $operation */
    #[DataProvider('operationsWithAnErrorGuard')]
    public function testFailedExecutionNeverInstallsItsPartialOutput(\Closure $operation, string $expectedMessage): void
    {
        $this->execSucceeds = false;
        $this->theOutputLanded();
        $this->installer->expects(self::never())->method('installNewVersion');
        $result = $operation($this->processor, $this->taskRunFile('/media/movie.mkv', 'mkv'));
        self::assertSame([true, $expectedMessage], [$result->isCommandFailure(), $result->getMessage()]);
        $this->processor->cleanup();
        self::assertFileDoesNotExist($this->tempFile);
    }

    /** @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $operation */
    #[DataProvider('operationsWithAnErrorGuard')]
    public function testMissingOutputNeverReachesInstallation(\Closure $operation, string $expectedMessage): void
    {
        $this->installer->expects(self::never())->method('installNewVersion');
        self::assertSame(true, $operation($this->processor, $this->taskRunFile('/media/movie.mkv', 'mkv'))->isFailure());
    }

    /** @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $operation */
    #[DataProvider('operationsWithAnErrorGuard')]
    public function testAnInstallFailureSurvivesEveryOperation(\Closure $operation, string $expectedMessage): void
    {
        $this->theOutputLanded();
        $this->installer->expects(self::once())->method('installNewVersion')
            ->willReturn(Result::fileSystemFailure('Cannot install output.'));
        $result = $operation($this->processor, $this->taskRunFile('/media/movie.mkv', 'mkv'));
        self::assertSame([true, 'Cannot install output.'], [$result->isCommandFailure(), $result->getMessage()]);
    }

    /** @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $operation */
    #[DataProvider('operationsWithAnErrorGuard')]
    public function testATimeoutNeverInstallsThePartialOutput(\Closure $operation, string $expectedMessage): void
    {
        $this->execTimesOut = true;
        $this->theOutputLanded();
        $this->installer->expects(self::never())->method('installNewVersion');
        $result = $operation($this->processor, $this->taskRunFile('/media/movie.mkv', 'mkv'));
        self::assertSame([true, str_replace('rc=1', 'Timed out.', $expectedMessage)], [$result->isCommandFailure(), $result->getMessage()]);
    }

    public function testFinalizeLeavesPacingToTheEngine(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');
        $this->givenAnOutputIsWaitingToBeInstalled($item);
        $this->installReturns();

        ob_start();
        $started = microtime(true);
        self::assertTrue($this->processor->finalize($item)->isSuccess());
        $elapsed = microtime(true) - $started;
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('Waiting', $output);
        self::assertLessThan(0.9, $elapsed);
    }

    public function testNoDelayMeansNoWaitAndNothingPrinted(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');
        $this->givenAnOutputIsWaitingToBeInstalled($item);
        $this->installReturns();

        ob_start();
        self::assertTrue($this->processor->finalize($item)->isSuccess());
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('Waiting', $output);
    }

    // cleanup()

    public function testCleanupRemovesTheTempFileTheLastRunLeftBehind(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();

        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isSuccess());
        self::assertFileExists($this->tempFile);

        $this->processor->cleanup();

        self::assertFileDoesNotExist($this->tempFile);
    }

    public function testCleanupIsSafeBeforeAnythingHasRun(): void
    {
        $this->processor->cleanup();
        $this->addToAssertionCount(1);
    }

    public function testGetTempFileReportsThePathTheLastRunUsed(): void
    {
        $this->processor->setFinalize(false);
        $this->theOutputLanded();
        self::assertTrue($this->processor->remux($this->taskRunFile('/media/movie.mkv', 'mkv'))->isSuccess());

        self::assertSame($this->tempFile, $this->processor->getTempFile());
    }

    /**
     * Covers interrupted operations with each Ignore errors and finalization setting.
     * @return iterable<string, array{\Closure(FfmpegProcessor, TaskRunFile): Result<mixed>, string, bool, bool, bool}>
     */
    public static function interruptedOperations(): iterable
    {
        $operations = iterator_to_array(self::operationsWithAnErrorGuard());
        $operations['trim with supplied output'] = [
            static fn(FfmpegProcessor $p, TaskRunFile $i) => $p->trimToVideoDuration($i, 12.0, dirname($i->getRealPath()) . '/ffmpeg-finalize.mkv'),
            'Trimming failed: rc=1',
        ];
        foreach ($operations as $name => [$operation, $message]) {
            foreach ([false, true] as $timeout) {
                foreach ([false, true] as $ignoreErrors) {
                    foreach ([false, true] as $finalize) {
                        yield $name . ' timeout=' . (int) $timeout . ' ignore=' . (int) $ignoreErrors . ' finalize=' . (int) $finalize
                            => [$operation, $message, $timeout, $ignoreErrors, $finalize];
                    }
                }
            }
        }
    }

    /**
     * An interrupted operation removes its output and keeps the source bytes.
     * @param \Closure(FfmpegProcessor, TaskRunFile): Result<mixed> $operation
     */
    #[DataProvider('interruptedOperations')]
    public function testInterruptedExecutionRemovesOutputAndPreservesTheOriginal(
        \Closure $operation,
        string $expectedMessage,
        bool $timeout,
        bool $ignoreErrors,
        bool $finalize,
    ): void {
        $this->execTimesOut = $timeout;
        $this->execStops = !$timeout;
        $this->processor->setIsIgnoreErrors($ignoreErrors);
        $this->processor->setFinalize($finalize);
        $this->theOutputLanded();
        $source = dirname($this->tempFile) . '/source.mkv';
        file_put_contents($source, 'ORIGINAL');
        $this->installer->expects(self::never())->method('installNewVersion');
        $this->tempPaths->expects(self::once())->method('release')->with($this->tempFile);

        $result = $operation($this->processor, $this->taskRunFile($source, 'mkv'));

        self::assertTrue($result->isCommandFailure());
        self::assertSame(str_replace('rc=1', $timeout ? 'Timed out.' : 'Command stopped by its caller.', $expectedMessage), $result->getMessage());
        self::assertFileDoesNotExist($this->tempFile);
        self::assertSame('ORIGINAL', file_get_contents($source));
    }

    /**
     * A writer FFmpeg stops with an error leaves the original where it was, with its bytes, whichever
     * container it writes and whichever of the copies ran.
     */
    public function testAWriterThatFailsLeavesTheOriginalWhereItWas(): void
    {
        $this->installer->expects(self::never())->method('installNewVersion');
        $this->execSucceeds = false;
        $this->theOutputLanded();
        $this->processor->setFinalize(true);
        $this->processor->setPreserveContainer(true);
        $folder = $this->createTemporaryDirectory('writer-fails');

        foreach (['mp4', 'm4v', 'mov'] as $extension) {
            $original = $folder . '/movie.' . $extension;
            file_put_contents($original, 'the original');
            $file = $this->taskRunFile($original, $extension);
            foreach ([
                $this->processor->remux($file),
                $this->processor->updateTrackLanguages($file, [1 => 'fra']),
                $this->processor->applyTrackEdits($file, ['-map', '0:0']),
                $this->processor->fixAac6ChannelLayout($file, []),
                $this->processor->trimToVideoDuration($file, 10.0, null),
            ] as $copy) {
                self::assertTrue($copy->isFailure());
            }
            self::assertStringEqualsFile($original, 'the original');
        }
    }
}

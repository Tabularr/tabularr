<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Mp4VideoEndFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/**
 * Which file `finalize()` installs, and the delay the processor was told to honor.
 *
 * {@see MkvMergeProcessorTest} stubs one fixed temp path for both the processor and the
 * provider, so "install the file this remux produced" and "derive a fresh temp path"
 * are the same string there and its `isset($this->tempFile) && … !== ''` choice is
 * unobservable. Here the provider's answer is allowed to move underneath the processor,
 * which is what a container singleton reused across files actually sees.
 */
#[AllowMockObjectsWithoutExpectations]
final class MkvMergeProcessorFinalizeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $sourcePath;

    /** What OutputTempPathProvider answers right now. Deliberately mutable. */
    private string $providerTempFile;

    /** @var CommandRunner&Stub */ private CommandRunner $commandRunner;
    /** @var FileInstaller&MockObject */ private FileInstaller $fileInstaller;

    private MkvMergeProcessor $processor;
    private bool $execTimesOut = false;
    private bool $execStops = false;
    /** @var OutputTempPathProvider&MockObject */
    private OutputTempPathProvider $tempPaths;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('mkvmerge-finalize');
        $this->sourcePath = $this->tempDir . '/Film (2020).mkv';
        file_put_contents($this->sourcePath, 'SOURCE');
        $this->providerTempFile = $this->tempDir . '/pass-1.tmp.mkv';

        $this->commandRunner = self::createStub(CommandRunner::class);
        $this->commandRunner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            // mkvmerge writes to whatever `-o` names.
            $argv = $command->argv();
            file_put_contents($argv[array_search('-o', $argv, true) + 1], 'REMUXED');
            if ($this->execTimesOut) {
                return Result::commandFailure('Timed out.');
            }
            if ($this->execStops) {
                return Result::noOp('Command stopped by its caller.');
            }
            return Result::success('ok');
        });
        $this->commandRunner->method('output')->willReturn('');
        $this->commandRunner->method('returnCode')->willReturnCallback(fn(): int => $this->execTimesOut || $this->execStops ? -1 : 0);
        $this->commandRunner->method('timedOut')->willReturnCallback(fn(): bool => $this->execTimesOut);

        $tempPathProvider = self::createMock(OutputTempPathProvider::class);
        $this->tempPaths = $tempPathProvider;
        $tempPathProvider->method('forSource')
            ->willReturnCallback(fn(): Result => Result::successWithString($this->providerTempFile));

        $this->fileInstaller = $this->createMock(FileInstaller::class);
        $this->fileInstaller->method('planNewVersionPath')->willReturn(Result::success());

        $sourceTracks = self::createStub(\App\MediaProcessing\Pipeline\Services\MkvSourceTracks::class);
        $sourceTracks->method('options')->willReturn(Result::successWithArray([]));
        $this->processor = new MkvMergeProcessor(
            new SpyLogger(),
            new ResultHandler(new SpyLogger()),
            $this->fileInstaller,
            $tempPathProvider,
            $this->commandRunner,
            ToolPaths::offPath(),
            $sourceTracks,
            UnreadSourceFactory::reading(),
            Mp4VideoEndFactory::reading(),
        );
    }

    private function item(): TaskRunFile
    {
        return new TaskRunFile($this->sourcePath);
    }

    /** @return Result<FileReplacement> */
    private function installed(): Result
    {
        return Result::successWithObject(
            FileReplacement::make($this->sourcePath, $this->tempDir . '/Film (2020) [CMv1].mkv', null),
            'installed',
        );
    }

    public function testFinalizeInstallsTheFileTheRemuxActuallyWroteNotAFreshlyDerivedPath(): void
    {
        $this->processor->setFinalize(false);
        self::assertTrue($this->processor->remux($this->item())->isSuccess());
        $writtenByTheRemux = $this->providerTempFile;

        // The provider now answers differently. A second file in the same batch, or
        // simply a new per-run temp name. finalize() must still install the bytes the
        // remux produced.
        $this->providerTempFile = $this->tempDir . '/pass-2.tmp.mkv';

        $this->fileInstaller->expects($this->once())
            ->method('installNewVersion')
            ->with(self::anything(), $writtenByTheRemux, null)
            ->willReturn($this->installed());

        self::assertTrue($this->processor->finalize($this->item())->isSuccess());
    }

    /**
     *  THE RECOMPUTED FALLBACK IS GONE, and its refusal is the assertion.
     *
     * This used to rebuild the temp path from the source name when nothing had remuxed,
     * which worked only because that name was a pure function of the source. An output
     * temp now carries a random suffix, so there is no second way to arrive at it, and
     * there never should have been: finalizing without a remux having claimed a path is a
     * caller bug, and the fallback turned it into an install of a file nobody wrote.
     *
     * Every real caller (ConvertToMkv, RepairUnreadableContainers, RebuildFrameCountMetadata, Remux, FixIsStreamable,
     * RebuildTrackSizeMetadata) calls `remux()` first, so none of them meets this.
     */
    public function testAStandaloneFinalizeRefusesRatherThanGuessingAPath(): void
    {
        $this->fileInstaller->expects($this->never())->method('installNewVersion');

        $result = $this->processor->finalize($this->item());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('before remux() claimed an output path', $result->getMessage());
    }

    public function testAFailedInstallFailsTheRemuxAndSaysWhyInOnePlace(): void
    {
        $this->fileInstaller->method('installNewVersion')->willReturn(Result::fileSystemFailure('disk full'));

        $result = $this->processor->remux($this->item());

        self::assertTrue($result->isFailure());
        // Both halves, in order: which step failed, and the reason it gave.
        self::assertSame('Remux finalize failed: disk full', $result->getMessage());
    }

    public function testFinalizeLeavesPacingToTheEngine(): void
    {
        $this->processor->setFinalize(false);
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());
        // finalize() installs the path the remux claimed, so a remux has to have run.
        $item = $this->item();
        self::assertTrue($this->processor->remux($item)->isSuccess());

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
        $this->processor->setFinalize(false);
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());
        $item = $this->item();
        self::assertTrue($this->processor->remux($item)->isSuccess());

        ob_start();
        self::assertTrue($this->processor->finalize($item)->isSuccess());
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('Waiting', $output);
    }

    /**
     * Covers interrupted remuxes with each Ignore errors and finalization setting.
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function interruptedRuns(): iterable
    {
        foreach ([false, true] as $timeout) {
            foreach ([false, true] as $ignoreErrors) {
                foreach ([false, true] as $finalize) {
                    yield 'timeout=' . (int) $timeout . ' ignore=' . (int) $ignoreErrors . ' finalize=' . (int) $finalize
                        => [$timeout, $ignoreErrors, $finalize];
                }
            }
        }
    }

    /** An interrupted remux removes its output before the caller receives the failure. */
    #[DataProvider('interruptedRuns')]
    public function testInterruptedRemuxRemovesOutputAndPreservesTheOriginal(bool $timeout, bool $ignoreErrors, bool $finalize): void
    {
        $this->execTimesOut = $timeout;
        $this->execStops = !$timeout;
        $this->processor->setIsIgnoreErrors($ignoreErrors);
        $this->processor->setFinalize($finalize);
        $this->fileInstaller->expects(self::never())->method('installNewVersion');
        $this->tempPaths->expects(self::once())->method('release')->with($this->providerTempFile);
        $item = $this->item();

        $result = $this->processor->remux($item);

        self::assertTrue($result->isCommandFailure());
        self::assertSame('Remuxing failed: ' . ($timeout ? 'Timed out.' : 'Command stopped by its caller.'), $result->getMessage());
        self::assertFileDoesNotExist($this->providerTempFile);
        self::assertSame('SOURCE', file_get_contents($this->sourcePath));
        self::assertNull($item->getReplacement());
    }
}

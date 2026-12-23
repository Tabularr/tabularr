<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Conversion\MkvConversionFailure;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Mp4VideoEndFactory;
use Tests\Support\Streaming\Mp4Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/**
 * Covers {@see MkvMergeProcessor}, which had no test at all.
 *
 * Most of the value is in the command string. mkvmerge is strictly positional: keep-list
 * and per-track flags are *pre-input* options and must appear before the source file,
 * while `--track-order` is a global option read after it. Emit those in the wrong places
 * and mkvmerge either rejects the call or, worse, applies the flags to the wrong
 * track. None of that is visible from the processor's Result, so the command itself is
 * captured and asserted.
 *
 * The rest is the guard sequence around it: dry run must not shell out, an empty or
 * missing output file must fail even when mkvmerge reported success, and a failure must
 * not reach the installer that trashes the original.
 */
#[AllowMockObjectsWithoutExpectations]
final class MkvMergeProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;
    /** @var Result<never>|null */
    private ?Result $namePlanRefusal = null;

    private string $tempDir;
    private string $sourcePath;
    private string $tempFile;
    private SpyLogger $logger;
    private LedgeredOutputTempPaths $tempPaths;
    private CommandRunner&MockObject $commandRunner;
    private FileInstaller&MockObject $fileInstaller;
    private MkvSourceTracks&MockObject $sourceTracks;
    private MkvMergeProcessor $processor;

    /** @var list<string> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = $this->createTemporaryDirectory('mkvmerge');
        $this->sourcePath = $this->tempDir . '/Film (2020).mkv';
        $this->tempFile = $this->tempDir . '/Film (2020).tmp.mkv';
        file_put_contents($this->sourcePath, 'SOURCE');

        $this->logger = new SpyLogger();
        $this->commandRunner = $this->createMock(CommandRunner::class);
        $this->fileInstaller = $this->createMock(FileInstaller::class);
        $this->fileInstaller->method('planNewVersionPath')->willReturnCallback(fn(): Result => $this->namePlanRefusal ?? Result::success());

        $this->sourceTracks = $this->createMock(MkvSourceTracks::class);

        $this->tempPaths = new LedgeredOutputTempPaths($this->tempFile);

        $this->processor = new MkvMergeProcessor(
            $this->logger,
            new ResultHandler($this->logger),
            $this->fileInstaller,
            $this->tempPaths,
            $this->commandRunner,
            ToolPaths::offPath(),
            $this->sourceTracks,
            UnreadSourceFactory::reading(),
            Mp4VideoEndFactory::reading(),
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function testNameRefusalPreventsRemuxEvenWhenInstallationIsDeferred(): void
    {
        $message = 'The output name cannot be installed. Settings → File Naming → Long Name Handling';
        $this->namePlanRefusal = Result::fileSystemFailure($message);
        $this->fileInstaller->expects(self::once())->method('planNewVersionPath')
            ->with(self::isInstanceOf(TaskRunFile::class), 'mkv')->willReturn(Result::fileSystemFailure($message));
        $this->commandRunner->expects(self::never())->method('run');
        $this->processor->setFinalize(false);

        $result = $this->processor->remux(new TaskRunFile('/media/source.mp4'));

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame($message, $result->getMessage());
    }

    /** mkvmerge says it finished with warnings when it stopped reading. A repair keeps what could be read. */
    #[\PHPUnit\Framework\Attributes\TestWith(['mkv', true, false, false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mkv', true, true, false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mkv', false, false, false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mkv', false, false, true, true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mp4', false, false, false, false])]
    public function testASourceThatCouldNotBeReadToItsEndIsNotInstalled(string $extension, bool $edits, bool $ignoreErrors, bool $isRepair, bool $installed): void
    {
        $this->commandRunner->method('run')->willReturnCallback(function (): Result {
            file_put_contents($this->tempFile, 'HALF OF THE FILM');

            return Result::success();
        });
        $this->commandRunner->method('output')->willReturn('Warning: an exception occurred. This usually indicates a damaged file structure. The file will not be processed further.');
        $this->sourceTracks->method('options')->willReturn(Result::successWithArray([]));
        $this->fileInstaller->expects($installed ? self::once() : self::never())->method('installNewVersion')
            ->willReturn(Result::fileSystemFailure('The install was asked for.'));
        $this->processor->setIsIgnoreErrors($ignoreErrors);
        $this->processor->setTrackEditArgs($edits ? ['--audio-tracks', '1'] : [], []);

        $result = $this->processor->remux(new TaskRunFile($this->tempDir . '/Film (2020).' . $extension), $isRepair);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($installed ? 'The install was asked for.' : 'could not be read to its end', $result->getMessage());
        self::assertFileExists($this->sourcePath);
    }

    /** A repair says what it could not read, and a whole source says nothing. */
    #[\PHPUnit\Framework\Attributes\TestWith(['', ''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['This usually indicates a damaged file structure. The file will not be processed further.', "The source could not be read to its end\nThis usually indicates a damaged file structure. The file will not be processed further."])]
    public function testARepairSaysWhatItCouldNotRead(string $output, string $unread): void
    {
        $this->commandRunner->method('run')->willReturnCallback(function (): Result {
            file_put_contents($this->tempFile, 'HALF OF THE FILM');

            return Result::success();
        });
        $this->commandRunner->method('output')->willReturn($output);
        $this->processor->setFinalize(false);

        $result = $this->processor->remux($this->item(), isRepair: true);

        self::assertTrue($result->isSuccess());
        self::assertSame($unread, $result->getValue());
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function realNamePolicies(): iterable
    {
        yield 'refuse a version tag past 255 bytes' => ['refuse', 259, false];
        yield 'fit a version tag past 255 bytes' => ['fit_file_names', 259, true];
        yield 'refuse a folder with no room for the title' => ['fit_windows_paths', 64, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('realNamePolicies')]
    public function testRealPolicyPlansA254ByteNameBeforeRemux(string $mode, int $limit, bool $toolRuns): void
    {
        $policy = \Tests\Support\Config\FixedLongNameConfig::policy($mode, $limit);
        $transfer = \Tests\Support\FileTransferFactory::sameDevice();
        $handler = new ResultHandler($this->logger);
        $style = self::createStub(\App\MediaProcessing\Metadata\VersionTagStyleFactory::class);
        $style->method('fromConfig')->willReturn(new \App\MediaProcessing\Metadata\VersionTagStyle(
            true,
            'MB',
            \App\MediaProcessing\Metadata\VersionTagWrap::Brackets,
            \App\MediaProcessing\Metadata\VersionTagPlacement::CustomFormats,
            '',
            '',
        ));
        $temps = self::createStub(OutputTempPathProvider::class);
        $temps->method('forSource')->willReturn(Result::successWithString($this->tempFile));
        $installer = new FileInstaller(
            new \App\Library\Rename\SidecarFiles($transfer, $handler, $policy, \Tests\Support\Library\OwedSidecarMovesFactory::repository()),
            self::createStub(\App\Library\Cleanup\TrashPathProvider::class),
            new \App\MediaProcessing\Metadata\VersionTagEditor(),
            $style,
            self::createStub(\App\Config\Cli\RunOptions::class),
            $this->logger,
            $handler,
            $transfer,
            $temps,
            $policy,
        );
        $runner = self::createMock(CommandRunner::class);
        $runner->expects($toolRuns ? self::once() : self::never())->method('run')
            ->willReturn(Result::commandFailure('Tool reached'));
        $processor = new MkvMergeProcessor($this->logger, $handler, $installer, $temps, $runner, ToolPaths::offPath(), $this->sourceTracks, UnreadSourceFactory::reading(), Mp4VideoEndFactory::reading());
        $source = $this->tempDir . '/' . 'Interseasons Gardeners (2020) - S01E04 - 004 - [Bluray-1080p][10bit][x265][FLAC 2.0][JA] - Golden Gardens Will Sustain the Soil Out of You Even If You Say You Cant Go On Strawberry Roses Have Such Big Buds Leaves Figs and Berries that Yo... -GROUPONE.mkv';
        self::assertSame(254, strlen(basename($source)));

        $result = $processor->remux(new TaskRunFile($source));

        self::assertTrue($result->isFailure());
        if ($toolRuns) {
            self::assertStringContainsString('Tool reached', $result->getMessage());
        } else {
            self::assertTrue($result->isFileSystemFailure());
            self::assertStringContainsString(\App\Core\Files\LongNamePolicy::SETTINGS_REFERENCE, $result->getMessage());
        }
    }

    // The end of an MP4's video

    /** The second MKV, which holds every frame, is the output, and a run told to ignore errors keeps the first. */
    #[TestWith([false, 'second.mkv'])]
    #[TestWith([true, 'Film (2020).tmp.mkv'])]
    public function testAnMp4WhoseVideoLostItsEndIsWrittenAgain(bool $ignoreErrors, string $output): void
    {
        $processor = $this->processorOfAFilmThatLosesItsEnd(2400);
        $processor->setIsIgnoreErrors($ignoreErrors);

        self::assertTrue($processor->remux(new TaskRunFile($this->tempDir . '/film.mp4'))->isSuccess());
        self::assertSame($output, basename($processor->getTempFile()));
    }

    public function testAnMp4WhoseVideoCannotBePutBackIsAFailureAndNothingIsInstalled(): void
    {
        $this->fileInstaller->expects(self::never())->method('installNewVersion');
        $processor = $this->processorOfAFilmThatLosesItsEnd(2349);
        $processor->setFinalize(true);

        $result = $processor->remux(new TaskRunFile($this->tempDir . '/film.mp4'));

        self::assertSame(MkvConversionFailure::FramesMissing, $result->getFailureReason());
        self::assertStringContainsString('51 frames are missing.', $result->getMessage());
    }

    /** @param int $again the frames mkvmerge writes of the video when it reads it by itself */
    private function processorOfAFilmThatLosesItsEnd(int $again): MkvMergeProcessor
    {
        $source = $this->tempDir . '/film.mp4';
        $second = $this->tempDir . '/second.mkv';
        file_put_contents($source, Mp4Fixture::videos([['frames' => 2400]]));
        $writes = static function (CommandLine $command): Result {
            file_put_contents($command->argv()[2], 'MKV');

            return Result::successWithInt(0);
        };
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback($writes);
        $this->sourceTracks->method('options')->willReturn(Result::successWithArray([]));
        $end = Mp4VideoEndFactory::reading([
            $source => ['tracks' => [['id' => 0, 'type' => 'video', 'properties' => []]]],
            $this->tempFile => Mp4VideoEndFactory::mkv([[2349, 0]]),
            $second => Mp4VideoEndFactory::mkv([[$again, 0]]),
        ], $runner, new LedgeredOutputTempPaths($second));
        $processor = new MkvMergeProcessor($this->logger, new ResultHandler($this->logger), $this->fileInstaller, $this->tempPaths, $runner, ToolPaths::offPath(), $this->sourceTracks, UnreadSourceFactory::reading(), $end);
        $processor->setFinalize(false);

        return $processor;
    }

    // The command string

    /** A plain remux is output, then input, and carries no --track-order at all. */
    public function testAPlainRemuxEmitsOutputThenInputAndNoTrackOrder(): void
    {
        $this->expectSuccessfulRun();
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());

        $result = $this->processor->remux($this->item());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            'mkvmerge -o ' . escapeshellarg($this->tempFile) . ' ' . escapeshellarg($this->sourcePath),
            $this->commands[0],
        );
        self::assertStringNotContainsString(
            '--track-order',
            $this->commands[0],
            'An empty order must omit the option, not emit it with a trailing empty value.',
        );
    }

    /** What mkvmerge does not read from another container is set from what the source holds. */
    public function testAnotherContainersTracksAreSetBeforeTheInput(): void
    {
        $source = $this->tempDir . '/Film (2020).mp4';
        $this->expectSuccessfulRun();
        $this->sourceTracks->expects(self::once())->method('options')->with($source)
            ->willReturn(Result::successWithArray(['--track-name', '1:English', '--default-track-flag', '1:0']));
        $this->processor->setFinalize(false);

        self::assertTrue($this->processor->remux(new TaskRunFile($source))->isSuccess());
        self::assertSame(
            'mkvmerge -o ' . escapeshellarg($this->tempFile) . ' --track-name 1:English --default-track-flag 1:0 ' . escapeshellarg($source),
            $this->commands[0],
        );
    }

    /** A conversion that cannot read the tracks would clear them. */
    public function testTracksThatCannotBeReadStopTheRemux(): void
    {
        $this->sourceTracks->method('options')->willReturn(Result::commandFailure('The tracks could not be read'));
        $this->commandRunner->expects(self::never())->method('run');
        $this->processor->setFinalize(false);

        $result = $this->processor->remux(new TaskRunFile($this->tempDir . '/Film (2020).mp4'));

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('The tracks could not be read', $result->getMessage());
    }

    /** An MKV holds every property already, and an edit of one names what it sets. */
    public function testAnMkvIsNotReadFirst(): void
    {
        $this->expectSuccessfulRun();
        $this->sourceTracks->expects(self::never())->method('options');
        $this->processor->setFinalize(false);

        self::assertTrue($this->processor->remux($this->item())->isSuccess());
    }

    /**
     * The positional contract. Pre-input flags belong between `-o <temp>` and the
     * source path; `--track-order` belongs after the source path. This asserts the
     * exact string rather than mere substring presence, because "the tokens are all
     * there" is precisely the state a wrong-order regression leaves behind.
     */
    public function testTrackEditFlagsPrecedeTheInputAndTrackOrderFollowsIt(): void
    {
        $this->expectSuccessfulRun();
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());
        // One argv element per token. An option and its value are two elements, not
        // one string. Passed as `'--audio-tracks 0,2'` mkvmerge would receive a single
        // argument of that name and reject it.
        $this->processor->setTrackEditArgs(
            ['--audio-tracks', '0,2', '--default-track-flag', '1:0', '--track-name', '1:English'],
            ['0:1', '0:0'],
        );

        self::assertTrue($this->processor->remux($this->item())->isSuccess());
        self::assertSame(
            'mkvmerge -o ' . escapeshellarg($this->tempFile)
            . ' --audio-tracks 0,2 --default-track-flag 1:0 --track-name 1:English'
            . ' ' . escapeshellarg($this->sourcePath)
            . ' --track-order 0:1,0:0',
            $this->commands[0],
        );
    }

    /**
     * The files of a DVD's subtitles follow the source, each off by default, and the source is read
     * alone, because they hold the subtitles of that VOB file and not of the ones numbered after it.
     */
    public function testSubtitleFilesFollowASourceReadAlone(): void
    {
        $this->expectSuccessfulRun();
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());
        $this->processor->setSubtitleFiles(['/tmp/a.idx', '/tmp/b.idx']);

        self::assertTrue($this->processor->remux($this->item())->isSuccess());
        self::assertSame(
            'mkvmerge -o ' . escapeshellarg($this->tempFile) . ' ' . escapeshellarg('=' . $this->sourcePath)
            . ' --default-track-flag 0:no /tmp/a.idx --default-track-flag 0:no /tmp/b.idx',
            $this->commands[0],
        );
    }

    /** A part of a long title that holds no subtitle, such as its credits, is read alone too, as the parts before it are. */
    public function testAVobOfADvdWithNoSubtitleIsReadAlone(): void
    {
        $this->expectSuccessfulRun();
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());
        $this->processor->setSubtitleFiles([]);

        self::assertTrue($this->processor->remux($this->item())->isSuccess());
        self::assertSame('mkvmerge -o ' . escapeshellarg($this->tempFile) . ' ' . escapeshellarg('=' . $this->sourcePath), $this->commands[0]);
    }

    /** Paths with spaces and parentheses are quoted. This is a shell command. */
    public function testBothPathsAreShellEscaped(): void
    {
        $this->expectSuccessfulRun();
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());

        self::assertTrue($this->processor->remux($this->item())->isSuccess());
        self::assertStringContainsString(escapeshellarg($this->sourcePath), $this->commands[0]);
        self::assertStringNotContainsString(
            ' ' . $this->sourcePath . ' ',
            $this->commands[0],
            'The bare path appearing unquoted would split on its spaces.',
        );
    }

    // Guards

    /** A dry run reports what it would do without shelling out or touching files. */
    public function testADryRunNeverShellsOut(): void
    {
        $this->commandRunner->expects($this->never())->method('run');
        $this->fileInstaller->expects($this->never())->method('installNewVersion');
        $this->processor->setIsDryRun(true);

        $result = $this->processor->remux($this->item());

        // NoOp is its own status: a dry run neither succeeded nor failed, and callers
        // branch on that third state. Reporting it as a plain success would make a
        // dry run indistinguishable from a real remux in every downstream summary.
        self::assertTrue($result->isNoOp(), 'A dry run must report NoOp, not success.');
        self::assertStringContainsString('Dry run', $result->getMessage());
    }

    /**
     * mkvmerge failing must stop before the installer, which trashes the original.
     * Installing on a failed remux is how a good file gets replaced by a broken one.
     */
    public function testAFailedRemuxNeverReachesTheInstaller(): void
    {
        $exploded = Result::commandFailure('mkvmerge exploded');
        $this->commandRunner->method('run')->willReturn($exploded);
        $this->commandRunner->method('returnCode')->willReturn(2);
        $this->commandRunner->method('output')->willReturn('mkvmerge: error');
        $this->fileInstaller->expects($this->never())->method('installNewVersion');

        $result = $this->processor->remux($this->item());

        self::assertTrue($result->isFailure());
        self::assertSame('Remuxing failed: mkvmerge exploded', $result->getMessage());
        // The cause rides along, so the Events page shows the failure and its cause as one row.
        self::assertSame($exploded, $result->getCause());
    }

    /**
     * mkvmerge exits non-zero on recoverable warnings too, so `ignoreErrors` lets the
     * run continue, but only as far as the output-file check, which is what actually
     * decides whether the remux produced something usable.
     */
    public function testIgnoreErrorsLetsANonZeroExitProceedToTheOutputCheck(): void
    {
        $this->commandRunner->method('run')->willReturnCallback(
            function (CommandLine $command): Result {
                $this->commands[] = $command->render();
                file_put_contents($this->tempFile, 'REMUXED');

                return Result::commandFailure('mkvmerge warned');
            },
        );
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());
        $this->processor->setIsIgnoreErrors(true);

        $result = $this->processor->remux($this->item());

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * The check that catches a silent mkvmerge. A zero exit with no output file means
     * the remux produced nothing; without this the installer would trash the original
     * and install a file that does not exist.
     */
    public function testAMissingOutputFileFailsEvenWhenMkvmergeReportedSuccess(): void
    {
        $this->commandRunner->method('run')->willReturnCallback(
            function (CommandLine $command): Result {
                $this->commands[] = $command->render();

                return Result::success('ok');   // deliberately writes no temp file
            },
        );
        $this->fileInstaller->expects($this->never())->method('installNewVersion');

        $result = $this->processor->remux($this->item());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not created or is empty', $result->getMessage());
    }

    /** A zero-byte output is the same failure. Present is not the same as usable. */
    public function testAnEmptyOutputFileIsTreatedAsAFailure(): void
    {
        $this->commandRunner->method('run')->willReturnCallback(
            function (CommandLine $command): Result {
                $this->commands[] = $command->render();
                file_put_contents($this->tempFile, '');

                return Result::success('ok');
            },
        );
        $this->fileInstaller->expects($this->never())->method('installNewVersion');

        $result = $this->processor->remux($this->item());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not created or is empty', $result->getMessage());
    }

    /**
     * `setFinalize(false)` is used by callers that chain several processors over one
     * temp file and install once at the end. The remux must succeed while leaving the
     * original in place.
     */
    public function testFinalizeCanBeDeferredSoTheOriginalIsLeftAlone(): void
    {
        $this->expectSuccessfulRun();
        $this->fileInstaller->expects($this->never())->method('installNewVersion');
        $this->processor->setFinalize(false);

        $result = $this->processor->remux($this->item());

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A failing install is reported as a failure, not swallowed into a success. */
    public function testAFailedInstallFailsTheRemux(): void
    {
        $this->expectSuccessfulRun();
        $this->fileInstaller->method('installNewVersion')
            ->willReturn(Result::fileSystemFailure('disk full'));

        $result = $this->processor->remux($this->item());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Remux finalize failed', $result->getMessage());
    }

    // finalize() extension forcing

    /**
     * mkvmerge always writes Matroska, so a non-mkv source changes container and the
     * installed file must take the .mkv extension. Passing null here would install
     * Matroska bytes under a .avi name.
     */
    public function testANonMkvSourceForcesTheInstalledExtensionToMkv(): void
    {
        $aviItem = new TaskRunFile($this->tempDir . '/Film (2020).avi');
        $this->sourceTracks->method('options')->willReturn(Result::successWithArray([]));
        // finalize() installs the path the remux claimed, so a remux has to have run.
        // It no longer rebuilds one from the source's name.
        $this->expectSuccessfulRun();
        $this->processor->setFinalize(false);
        self::assertTrue($this->processor->remux($aviItem)->isSuccess());

        $this->fileInstaller->expects($this->once())
            ->method('installNewVersion')
            ->with($aviItem, $this->tempFile, 'mkv')
            ->willReturn($this->installed());

        $result = $this->processor->finalize($aviItem);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** An mkv source keeps its own name. No extension is forced. */
    public function testAnMkvSourceForcesNoExtension(): void
    {
        $item = $this->item();
        $this->expectSuccessfulRun();
        $this->processor->setFinalize(false);
        self::assertTrue($this->processor->remux($item)->isSuccess());

        $this->fileInstaller->expects($this->once())
            ->method('installNewVersion')
            ->with($item, $this->tempFile, null)
            ->willReturn($this->installed());

        $result = $this->processor->finalize($item);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->tempDir . '/Film (2020).mkv', $result->getValue());
    }

    // cleanup()

    /** Cleanup removes the temp file so a failed run leaves no half-remuxed litter. */
    public function testCleanupRemovesTheTempFile(): void
    {
        $this->expectSuccessfulRun();
        $this->fileInstaller->method('installNewVersion')->willReturn($this->installed());
        self::assertTrue($this->processor->remux($this->item())->isSuccess());
        self::assertFileExists($this->tempFile);

        $this->processor->cleanup();

        self::assertFileDoesNotExist($this->tempFile);
    }

    /** A locked temp file is the sweeper's, so its row stays. A folder stands for it, which no account deletes as a file. */
    public function testATempFileThatStaysKeepsItsRowAndIsLogged(): void
    {
        $this->expectSuccessfulRun();
        $this->processor->setFinalize(false);
        self::assertTrue($this->processor->remux($this->item())->isSuccess());
        unlink($this->tempFile);
        mkdir($this->tempFile);

        $this->processor->cleanup();

        self::assertTrue($this->tempPaths->isRecorded($this->tempFile));
        self::assertStringContainsString('A temporary file could not be deleted', implode("\n", $this->logger->messagesAt(LogLevel::Warning)));
    }

    /** Cleanup before any remux must not fatal on the never-assigned temp path. */
    public function testCleanupIsSafeBeforeAnyRemux(): void
    {
        $this->processor->cleanup();

        self::assertFileDoesNotExist($this->tempFile);
    }

    // Helpers

    /** Records the command and writes a plausible output file, as mkvmerge would. */
    private function expectSuccessfulRun(): void
    {
        $this->commandRunner->method('run')->willReturnCallback(
            function (CommandLine $command): Result {
                $this->commands[] = $command->render();
                file_put_contents($this->tempFile, 'REMUXED');

                return Result::success('ok');
            },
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
            FileReplacement::make($this->sourcePath, $this->tempDir . '/Film (2020).mkv', null),
            'installed',
        );
    }
}

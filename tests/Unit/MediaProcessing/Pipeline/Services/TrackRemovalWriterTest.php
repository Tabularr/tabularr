<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/** The shared writer removes the same stream orders for either kind and refuses incomplete identities. */
final class TrackRemovalWriterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{'audio'|'subtitle'|'video', bool}> */
    public static function mkvCases(): iterable
    {
        foreach (['audio', 'subtitle', 'video'] as $kind) {
            foreach ([false, true] as $hold) {
                yield $kind . ($hold ? ' staged' : ' accepted') => [$kind, $hold];
            }
        }
    }

    /** @param 'audio'|'subtitle'|'video' $kind */
    #[DataProvider('mkvCases')]
    public function testMkvArgumentsAndTheSameInstallPath(string $kind, bool $hold): void
    {
        $temp = $this->createTemporaryDirectory('track-writer') . '/remux.mkv';
        $source = dirname($temp) . '/Movie.mkv';
        $file = new TaskRunFile($source);
        $file->setHoldsOutput($hold);
        $paths = self::createStub(OutputTempPathProvider::class);
        $paths->method('forSource')->willReturn(Result::successWithString($temp));
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::once())->method('run')->willReturnCallback(function (CommandLine $command) use ($kind, $temp, $source): Result {
            self::assertSame(['mkvmerge', '-o', $temp, '--' . $kind . '-tracks', '!0,4', $source], $command->argv());
            file_put_contents($temp, 'remuxed');
            return Result::success();
        });
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects(self::once())->method('installNewVersion')->with($file, $temp)->willReturnCallback(static function (TaskRunFile $file) use ($hold): Result {
            self::assertSame($hold, $file->holdsOutput());
            return Result::success();
        });
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::never())->method('applyTrackEdits');
        $writer = new TrackRemovalWriter(new ResultHandler(new SpyLogger()), $installer, $paths, $commands, ToolPaths::offPath(), $ffmpeg, self::createStub(RunOptions::class), UnreadSourceFactory::reading());
        $result = $writer->remove($file, $kind, [0, 4]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** mkvmerge says it finished with warnings when a read failed partway. */
    public function testASourceThatCouldNotBeReadToItsEndKeepsItsTracks(): void
    {
        $temp = $this->createTemporaryDirectory('track-writer') . '/remux.mkv';
        $paths = self::createStub(OutputTempPathProvider::class);
        $paths->method('forSource')->willReturn(Result::successWithString($temp));
        $commands = self::createStub(CommandRunner::class);
        $commands->method('run')->willReturnCallback(static function () use ($temp): Result {
            file_put_contents($temp, 'half of the film');

            return Result::success();
        });
        $commands->method('output')->willReturn('This usually indicates a damaged file structure. The file will not be processed further.');
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects(self::never())->method('installNewVersion');
        $writer = new TrackRemovalWriter(new ResultHandler(new SpyLogger()), $installer, $paths, $commands, ToolPaths::offPath(), self::createStub(FfmpegProcessor::class), self::createStub(RunOptions::class), UnreadSourceFactory::reading());

        $result = $writer->remove(new TaskRunFile(dirname($temp) . '/Movie.mkv'), 'audio', [1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not be read to its end', $result->getMessage());
        self::assertFileDoesNotExist($temp);
    }

    /** @return iterable<string, array{'audio'|'subtitle'|'video', string}> */
    public static function ffmpegCases(): iterable
    {
        foreach (['audio', 'subtitle', 'video'] as $kind) {
            foreach (['mp4', 'm4v', 'mov'] as $container) {
                yield $kind . ' ' . $container => [$kind, $container];
            }
        }
    }

    /** @param 'audio'|'subtitle'|'video' $kind */
    #[DataProvider('ffmpegCases')]
    public function testFfmpegArgumentsKeepEveryOtherStreamAndTheContainer(string $kind, string $container): void
    {
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::never())->method('run');
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::once())->method('setIsDryRun')->with(false);
        $ffmpeg->expects(self::once())->method('setIsIgnoreErrors')->with(true);
        $ffmpeg->expects(self::once())->method('setFinalize')->with(true);
        $ffmpeg->expects(self::once())->method('setPreserveContainer')->with(true);
        $ffmpeg->expects(self::once())->method('setForcedOutputContainer')->with(null);
        $file = new TaskRunFile('/library/Movie.' . $container);
        $ffmpeg->expects(self::once())->method('applyTrackEdits')->with($file, ['-map', '0', '-map', '-0:0', '-map', '-0:4'])->willReturn(Result::success());
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $run = self::createStub(RunOptions::class);
        $run->method('isIgnoreErrors')->willReturn(true);
        $writer = new TrackRemovalWriter(new ResultHandler(new SpyLogger()), $installer, self::createStub(OutputTempPathProvider::class), $commands, ToolPaths::offPath(), $ffmpeg, $run, UnreadSourceFactory::reading());
        $result = $writer->remove($file, $kind, [0, 4]);
        self::assertTrue($result->isSuccess());
    }

    /** @return iterable<string, array{'audio'|'subtitle'|'video', ?int, string}> */
    public static function invalidOrders(): iterable
    {
        foreach (['audio', 'subtitle', 'video'] as $kind) {
            foreach ([null, -1] as $order) {
                foreach (['mkv', 'mp4'] as $container) {
                    yield $kind . ' ' . var_export($order, true) . ' ' . $container => [$kind, $order, $container];
                }
            }
        }
    }

    /** @param 'audio'|'subtitle'|'video' $kind */
    #[DataProvider('invalidOrders')]
    public function testInvalidOrdersRefuseBeforePlanningOrWriting(string $kind, ?int $order, string $container): void
    {
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects(self::never())->method('planNewVersionPath');
        $installer->expects(self::never())->method('installNewVersion');
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::never())->method('run');
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::never())->method('applyTrackEdits');
        $writer = new TrackRemovalWriter(new ResultHandler(new SpyLogger()), $installer, self::createStub(OutputTempPathProvider::class), $commands, ToolPaths::offPath(), $ffmpeg, self::createStub(RunOptions::class), UnreadSourceFactory::reading());
        $result = $writer->remove(new TaskRunFile('/library/Movie.' . $container), $kind, [0, $order]);
        self::assertTrue($result->isInvalidMetadataFailure());
        self::assertStringContainsString('stream order', $result->getMessage());
    }

    /**
     * A dry run asks the copy of a MOV whether it would lose a language, as a dry run of the copy,
     * and writes nothing, while an MKV, an MP4, and an M4V keep every language and are asked nothing.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['mov', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mp4', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mkv', false])]
    public function testADryRunAsksOnlyTheCopyOfAMov(string $extension, bool $asked): void
    {
        $file = new TaskRunFile('/library/Movie.' . $extension);
        $refusal = Result::invalidArgumentFailure(MovLanguageRefusal::sentence('the language Zulu'), \App\Core\Models\LogLevel::Info, MovLanguageRefusal::NotHeld);
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($asked ? self::once() : self::never())->method('applyTrackEdits')
            ->with($file, ['-map', '0', '-map', '-0:2'])->willReturn(Result::commandFailure($refusal->getMessage())->withCause($refusal));
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::never())->method('run');
        $writer = new TrackRemovalWriter(new ResultHandler(new SpyLogger()), self::createStub(FileInstaller::class), self::createStub(OutputTempPathProvider::class), $commands, ToolPaths::offPath(), $ffmpeg, self::createStub(RunOptions::class), UnreadSourceFactory::reading());

        $checked = $writer->checkInADryRun($file, 'audio', [2]);

        self::assertSame($asked ? 'A MOV file cannot hold the language Zulu. Convert this video to MKV first' : null, MovLanguageRefusal::in($checked)?->getMessage());
    }
}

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
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/**
 * FfmpegProcessor's value is the ffmpeg argv it assembles. These tests capture the command
 * string handed to CommandRunner::run() and assert the pieces (never one exact escaped string,
 * since escapeshellarg quotes differ Windows vs Linux). They deliberately let the post-exec
 * "temp file exists" check fail. The command is already captured by then, which is all we
 * assert; finalize is turned off so the FileInstaller is never touched.
 */
final class FfmpegProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $capturedCommand = '';
    private FfmpegProcessor $processor;

    protected function setUp(): void
    {
        /** @var CommandRunner&MockObject $exec */
        $exec = self::createStub(CommandRunner::class);
        $exec->method('run')->willReturnCallback(function (CommandLine $command): Result {
            // Joined unquoted, because render() quotes for the host, and POSIX quotes the `?` of `0:s?`.
            $this->capturedCommand = implode(' ', $command->argv());
            return Result::success();
        });
        // mediainfo planning path reads output(); harmless empty media for other paths.
        $exec->method('output')->willReturn('{"media":{"track":[]}}');
        $exec->method('returnCode')->willReturn(0);

        /** @var OutputTempPathProvider&MockObject $tempPaths */
        $tempPaths = self::createStub(OutputTempPathProvider::class);
        $tempPaths->method('forSource')->willReturn(Result::successWithString('/tmp/proc/.movie.mkv'));

        $planningInstaller = self::createStub(FileInstaller::class);
        $planningInstaller->method('planNewVersionPath')->willReturn(Result::success());

        $verifier = self::createStub(\App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier::class);
        $verifier->method('attachedPictures')->willReturn(Result::successWithArray([]));

        $this->processor = new FfmpegProcessor(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $planningInstaller,
            $tempPaths,
            TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')),
            $exec,
            self::createStub(SubtitleContainerAnalyzer::class),
            ToolPaths::offPath(),
            $verifier,
            streamCopy: \Tests\Support\Mp4StreamCopyFactory::unchanged(),
        );
        $this->processor->setFinalize(false);
    }

    // updateTrackTitles

    public function testUpdateTrackTitlesBuildsPerStreamAndGeneralMetadata(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->updateTrackTitles($item, [
            ['streamType' => 'a', 'streamIndex' => 1, 'newTitle' => 'Commentary'],
            ['streamType' => 'g', 'newTitle' => 'MyMovie'],
        ]);
        self::assertTrue($result->isFailure());

        $cmd = $this->capturedCommand;
        $this->assertStringContainsString('ffmpeg -i ', $cmd);
        $this->assertStringContainsString('/media/movie.mkv', $cmd);
        $this->assertStringContainsString('-c copy -map 0', $cmd);
        $this->assertStringContainsString('-metadata:s:1 ', $cmd);
        $this->assertStringContainsString('title=Commentary', $cmd);
        $this->assertStringContainsString('title=MyMovie', $cmd);
        // container preserved by default. No explicit muxer
        $this->assertStringNotContainsString('-f matroska', $cmd);
    }

    public function testUpdateTrackTitlesForcesMatroskaWhenContainerNotPreserved(): void
    {
        $this->processor->setPreserveContainer(false);
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->updateTrackTitles($item, [
            ['streamType' => 's', 'streamIndex' => 0, 'newTitle' => 'Subs'],
        ]);
        self::assertTrue($result->isFailure());

        $this->assertStringContainsString('-metadata:s:0 ', $this->capturedCommand);
        $this->assertStringContainsString('-f matroska', $this->capturedCommand);
    }

    public function testUpdateTrackTitlesRejectsInvalidStreamSelector(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->updateTrackTitles($item, [
            ['streamType' => 'x', 'streamIndex' => 0, 'newTitle' => 'Nope'],
        ]);

        $this->assertTrue($result->isFailure());
        $this->assertSame('', $this->capturedCommand); // never reached exec
    }

    public function testUpdateTrackTitlesRejectsNegativeStreamIndex(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->updateTrackTitles($item, [
            ['streamType' => 'a', 'streamIndex' => -1, 'newTitle' => 'Nope'],
        ]);

        $this->assertTrue($result->isFailure());
    }

    public function testUpdateTrackTitlesReturnsNoOpForEmptyUpdates(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->updateTrackTitles($item, []);

        $this->assertTrue($result->isNoOp());
        $this->assertSame('', $this->capturedCommand);
    }

    public function testUpdateTrackTitlesDryRunSkipsExec(): void
    {
        $this->processor->setIsDryRun(true);
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->updateTrackTitles($item, [
            ['streamType' => 'a', 'streamIndex' => 0, 'newTitle' => 'X'],
        ]);

        $this->assertTrue($result->isNoOp());
        $this->assertSame('', $this->capturedCommand);
    }

    // applyTrackEdits

    public function testApplyTrackEditsWrapsPreEscapedArgsBetweenInputAndOutput(): void
    {
        $item = $this->taskRunFile('/media/movie.mp4', 'mp4');

        $result = $this->processor->applyTrackEdits($item, [
            '-map 0:0',
            '-disposition:a:0 default',
            '-metadata:s:a:0 title=Foo',
        ]);
        self::assertTrue($result->isFailure());

        $cmd = $this->capturedCommand;
        $this->assertStringContainsString('ffmpeg -y -i ', $cmd);
        $this->assertStringContainsString('/media/movie.mp4', $cmd);
        $this->assertStringContainsString('-c copy', $cmd);
        $this->assertStringContainsString('-map 0:0', $cmd);
        $this->assertStringContainsString('-disposition:a:0 default', $cmd);
        $this->assertStringContainsString('-metadata:s:a:0 title=Foo', $cmd);
        $this->assertStringContainsString('-movflags +faststart -max_muxing_queue_size 9999', $cmd);
    }

    public function testApplyTrackEditsReturnsNoOpForEmptyArgs(): void
    {
        $item = $this->taskRunFile('/media/movie.mp4', 'mp4');

        $result = $this->processor->applyTrackEdits($item, []);

        $this->assertTrue($result->isNoOp());
        $this->assertSame('', $this->capturedCommand);
    }

    // fixAac6ChannelLayout

    public function testFixAac6ChannelLayoutReEncodesMatchingTrackAndCopiesOthers(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->fixAac6ChannelLayout($item, [
            0 => ['format' => 'AAC', 'channels' => '6', 'channel_layout' => 'L R C Cb Lb Rb', 'bitrate' => '256k'],
            1 => ['format' => 'AC-3', 'channels' => '6', 'channel_layout' => 'L R C LFE Lb Rb'],
        ]);
        self::assertTrue($result->isFailure());

        $cmd = $this->capturedCommand;
        $this->assertStringContainsString('-c copy -map 0:v', $cmd);
        // track 0 matches. Re-encode
        $this->assertStringContainsString('-map 0:a:0 -c:a:0 aac -b:a:0 256k -ac:a:0 6', $cmd);
        // track 1 does not match. Plain copy-map
        $this->assertStringContainsString('-map 0:a:1', $cmd);
        $this->assertStringNotContainsString('-c:a:1', $cmd);
        $this->assertStringContainsString('-map 0:s? -map 0:d? -map 0:t? -max_muxing_queue_size 9999', $cmd);
        $this->assertStringNotContainsString('matroska', $cmd);
    }

    public function testFixAac6ChannelLayoutUsesFallbackBitrateWhenTrackReportsNone(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->fixAac6ChannelLayout($item, [
            0 => ['format' => 'AAC', 'channels' => '6', 'channel_layout' => 'L R C Cb Lb Rb'],
        ], '448k');
        self::assertTrue($result->isFailure());

        $this->assertStringContainsString('-b:a:0 448k', $this->capturedCommand);
    }

    // trimToVideoDuration

    public function testTrimToVideoDurationBuildsTimeLimitedStreamCopy(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->trimToVideoDuration($item, 12.5, null);
        self::assertTrue($result->isFailure());

        $cmd = $this->capturedCommand;
        $this->assertStringContainsString('-c copy -map 0 -t 12.5', $cmd);
        $this->assertStringNotContainsString('-f matroska', $cmd);
        $this->assertStringContainsString('/media/movie.mkv', $cmd);
    }

    // remux (generic, container-preserving)

    public function testRemuxPreservingContainerBuildsGenericStreamCopy(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->remux($item);
        self::assertTrue($result->isFailure());

        $cmd = $this->capturedCommand;
        $this->assertStringContainsString('ffmpeg -i ', $cmd);
        $this->assertStringContainsString('-map 0 -map_metadata 0 -map_chapters 0 -c copy', $cmd);
        // target container is null (preserve). No forced muxer, and .mkv is not mp4-family
        $this->assertStringNotContainsString('-f ', $cmd);
        $this->assertStringNotContainsString('+faststart', $cmd);
    }

    public function testRemuxDryRunSkipsExec(): void
    {
        $this->processor->setIsDryRun(true);
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        $result = $this->processor->remux($item);

        $this->assertTrue($result->isNoOp());
        $this->assertSame('', $this->capturedCommand);
    }

    // resolveFfmpegMuxer (pure, via reflection)

    public function testResolveFfmpegMuxerMapsContainers(): void
    {
        $ref = new \ReflectionMethod(FfmpegProcessor::class, 'resolveFfmpegMuxer');

        $this->assertSame('matroska', $ref->invoke($this->processor, 'mkv'));
        $this->assertSame('mp4', $ref->invoke($this->processor, 'm4v'));
        $this->assertSame('avi', $ref->invoke($this->processor, 'avi')); // default passthrough
    }

    // Helpers

    /**
     * @return TaskRunFile&MockObject
     */
    private function taskRunFile(string $realPath, string $extension): TaskRunFile
    {
        /** @var TaskRunFile&MockObject $item */
        $item = self::createStub(TaskRunFile::class);
        $item->method('getRealPath')->willReturn($realPath);
        $item->method('getExtension')->willReturn($extension);
        return $item;
    }

    public function testFixAac6ChannelLayoutMatchesEveryListedLayout(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        self::assertTrue($this->processor->fixAac6ChannelLayout($item, [
            0 => ['format' => 'AAC', 'channels' => '6', 'channel_layout' => 'L R C Cb Lb Rb', 'bitrate' => '256k'],
            1 => ['format' => 'AAC', 'channels' => '6', 'channel_layout' => 'C L R Ls Rs LFE', 'bitrate' => '256k'],
        ], '384k', ['C L R Ls Rs LFE'])->isFailure());




        $this->assertStringContainsString('-map 0:a:1 -c:a:1 aac', $this->capturedCommand);
        $this->assertStringNotContainsString('-c:a:0', $this->capturedCommand, 'the default layout is no longer listed');
    }

    public function testFixAac6ChannelLayoutUsesTheChosenCodecAndBitrate(): void
    {
        $item = $this->taskRunFile('/media/movie.mkv', 'mkv');

        self::assertTrue($this->processor->fixAac6ChannelLayout($item, [
            0 => ['format' => 'AAC', 'channels' => '6', 'channel_layout' => 'L R C Cb Lb Rb', 'bitrate' => '256k'],
        ], '384k', [FfmpegProcessor::AAC_INCOMPATIBLE_LAYOUT], 'eac3', 640)->isFailure());



        $this->assertStringContainsString('-map 0:a:0 -c:a:0 eac3 -b:a:0 640k -ac:a:0 6', $this->capturedCommand);
    }
}

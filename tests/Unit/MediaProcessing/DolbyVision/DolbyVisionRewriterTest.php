<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\DolbyVision;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\DolbyVision\DolbyVisionContainer;
use App\MediaProcessing\DolbyVision\DolbyVisionRewriter;
use App\MediaProcessing\DolbyVision\DolbyVisionStream;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Mp4DolbyVisionFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/** The commands that write a video again with its Dolby Vision data changed or removed. */
final class DolbyVisionRewriterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Every stream copy of a Dolby Vision file into an MP4 keeps the record a player reads, and the
     * one that removes the data must not, or the file would say it holds Dolby Vision it has not.
     */
    public function testAnMp4WhoseDolbyVisionIsRemovedLosesTheRecordToo(): void
    {
        $dir = $this->createTemporaryDirectory('dolby-vision');
        $commands = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$commands): Result {
            $commands[] = $command->argv();

            return Result::success();
        });
        $runner->method('stdout')->willReturn('');
        $runner->method('output')->willReturn('');
        $rewriter = self::rewriter($runner, $dir);

        $result = $rewriter->remove('/media/Film.mp4', DolbyVisionContainer::Mpeg4, new DolbyVisionStream(8, 'HEVC', 'BL+RPU', 'HDR10', 0));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $written = array_last($commands) ?? [];
        self::assertContains('filter_units=remove_types=62|63', $written);
        self::assertSame(['normal'], array_map(static fn(int $at): string => $written[$at + 1], array_keys($written, '-strict', true)));
    }

    /**
     * The converted video and the source's other tracks are two inputs of one FFmpeg command, which stores
     * them apart while a subtitle track has no line, so the MP4 is copied once more from itself alone,
     * with the Dolby Vision record kept, and the first copy goes. The video has an HDR10 picture, so it
     * is tagged `hvc1`, which a player with no Dolby Vision plays too.
     */
    public function testAnMp4WhoseVideoIsConvertedIsCopiedOnceMoreFromItself(): void
    {
        $dir = $this->createTemporaryDirectory('dolby-vision');
        $commands = [];
        $summary = "Summary:\n  Frames: 24\n  Profile: 8\n  DM version: 2 (CM v4.0)\n";
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$commands): Result {
            $commands[] = $command->argv();
            if ($command->argv()[0] === 'ffmpeg') {
                file_put_contents((string) array_last($command->argv()), 'written');
            }

            return Result::success();
        });
        $runner->method('stdout')->willReturn($summary);
        $runner->method('output')->willReturn($summary);

        $result = self::rewriter($runner, $dir)->convertToProfile81('/media/Film.mp4', DolbyVisionContainer::Mpeg4, new DolbyVisionStream(7, 'HEVC', 'BL+EL+RPU', 'HDR10', 0));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        [$first, $second] = array_slice(array_values(array_filter($commands, static fn(array $argv): bool => $argv[0] === 'ffmpeg')), -2);
        self::assertCount(2, array_keys($first, '-i', true));
        self::assertCount(1, array_keys($second, '-i', true));
        self::assertSame(array_last($first), $second[(int) array_search('-i', $second, true) + 1]);
        self::assertSame($result->getValue()->path, array_last($second));
        foreach ([$first, $second] as $argv) {
            self::assertSame('hvc1', $argv[(int) array_search('-tag:v:0', $argv, true) + 1]);
            self::assertContains('unofficial', $argv);
        }
        self::assertFileDoesNotExist((string) array_last($first));
        self::assertFileExists($result->getValue()->path);
    }

    private static function rewriter(CommandRunner $runner, string $dir): DolbyVisionRewriter
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::successWithArray(Mp4DolbyVisionFactory::DOLBY_VISION_STREAMS));

        return new DolbyVisionRewriter(
            ToolPaths::offPath(),
            $runner,
            OutputTempPaths::under($dir),
            Mp4DolbyVisionFactory::streamCopy(),
            $probe,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }
}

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
        $rewriter = new DolbyVisionRewriter(
            ToolPaths::offPath(),
            $runner,
            OutputTempPaths::under($dir),
            Mp4DolbyVisionFactory::streamCopy(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );

        $result = $rewriter->remove('/media/Film.mp4', DolbyVisionContainer::Mpeg4, new DolbyVisionStream(8, 'HEVC', 'BL+RPU', 'HDR10', 0));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $written = array_last($commands) ?? [];
        self::assertContains('filter_units=remove_types=62|63', $written);
        self::assertSame(['normal'], array_map(static fn(int $at): string => $written[$at + 1], array_keys($written, '-strict', true)));
    }
}

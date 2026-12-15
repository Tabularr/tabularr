<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Streaming\VideoCopyCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

final class VideoCopyCheckTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> what ffprobe 7.1 answered for each file */
    public static function streams(): iterable
    {
        yield 'HEVC with B-frames' => ['{"streams":[{"codec_name":"hevc","has_b_frames":2}]}', true];
        yield 'HEVC without B-frames' => ['{"streams":[{"codec_name":"hevc","has_b_frames":0}]}', false];
        yield 'H.264 with B-frames' => ['{"streams":[{"codec_name":"h264","has_b_frames":2}]}', true];
        yield 'H.264 without B-frames' => ['{"streams":[{"codec_name":"h264","has_b_frames":0}]}', false];
        yield 'MPEG-4 without B-frames, which no browser plays' => ['{"streams":[{"codec_name":"mpeg4","has_b_frames":0}]}', true];
        yield 'no video' => ['{"streams":[]}', false];
        yield 'an answer that is no JSON' => ['moov atom not found', false];
    }

    #[DataProvider('streams')]
    public function testAnAviIsEncodedWhenACopyOfItCannotPlay(string $answer, bool $needsEncode): void
    {
        self::assertSame($needsEncode, self::check($answer)->needsEncode('/movies/Tide (2004).avi', 'AVI'));
    }

    public function testAFileFfprobeCannotReadIsLeftToTheStream(): void
    {
        self::assertFalse(self::check('', Result::commandFailure('No such file'))->needsEncode('/movies/Tide (2004).avi', 'avi'));
    }

    /** Every other container keeps a display time for each picture, so an MKV that holds HEVC is copied and never probed. */
    public function testOnlyAnAviIsProbed(): void
    {
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::never())->method('run');
        $check = new VideoCopyCheck($commands, ToolPaths::offPath(), self::createStub(LoggerInterface::class));

        foreach (['mkv', 'mp4', 'mov', ''] as $extension) {
            self::assertFalse($check->needsEncode('/movies/Tide (2004).' . $extension, $extension));
        }
    }

    /** Most AVI files hold MPEG-4, which the stored MediaInfo says without a read of the file. */
    public function testAFormatNoBrowserPlaysIsKnownWithoutAProbe(): void
    {
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::never())->method('run');
        $check = new VideoCopyCheck($commands, ToolPaths::offPath(), self::createStub(LoggerInterface::class));

        self::assertTrue($check->needsEncode('/movies/Tide (2004).avi', 'avi', 'MPEG-4 Visual'));
    }

    /** The formats a browser may play still depend on the B-frames, which MediaInfo does not say. */
    public function testAFormatABrowserMayPlayIsStillProbed(): void
    {
        foreach (['AVC', 'HEVC', '', null] as $format) {
            self::assertFalse(self::check('{"streams":[{"codec_name":"h264","has_b_frames":0}]}')->needsEncode('/movies/Tide (2004).avi', 'avi', $format));
            self::assertTrue(self::check('{"streams":[{"codec_name":"h264","has_b_frames":2}]}')->needsEncode('/movies/Tide (2004).avi', 'avi', $format));
        }
    }

    /** @param Result<mixed>|null $result */
    private static function check(string $answer, ?Result $result = null): VideoCopyCheck
    {
        $commands = self::createStub(CommandRunner::class);
        $commands->method('run')->willReturnCallback(static function (CommandLine $command) use ($result): Result {
            self::assertContains('stream=codec_name,has_b_frames', $command->argv());

            return $result ?? Result::success();
        });
        $commands->method('output')->willReturn($answer);

        return new VideoCopyCheck($commands, ToolPaths::offPath(), self::createStub(LoggerInterface::class));
    }
}

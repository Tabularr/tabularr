<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/**
 * {@see SpeechProfileReader} tells how far a read has got from the values FFmpeg wrote so far,
 * one 4-byte value for each hundredth of a second of the track, however FFmpeg splits them.
 */
final class SpeechProfileReaderTest extends TestCase
{
    public function testEachPieceOfOutputSaysHowManySecondsAreRead(): void
    {
        $runner = $this->createStub(CommandRunner::class);
        $runner->method('runWatched')->willReturnCallback(static function ($command, $timeout, \Closure $onOutput): Result {
            // 60 seconds, then half a value, then the rest of 90 seconds.
            $onOutput(str_repeat("\x00", 4 * 6_000), '');
            $onOutput("\x00\x00", '');
            $onOutput(str_repeat("\x00", 4 * 3_000 - 2), '');

            return Result::success();
        });
        $reader = new SpeechProfileReader($runner, ToolPaths::offPath(), $this->createStub(FfprobeClient::class), new LanguageUtils(), new ResultHandler($this->createStub(LoggerInterface::class)));
        $heard = [];

        $read = $reader->read('/videos/film.mkv', new SpeechAudioTrack(0, 'eac3', 6, '5.1(side)', 'EN', ''), static fn(): bool => false, static function (float $seconds) use (&$heard): void {
            $heard[] = $seconds;
        });

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([60.0, 60.0, 90.0], $heard);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileReader;
use App\Streaming\SourceProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\PageReadsFactory;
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
        $reader = new SpeechProfileReader($runner, ToolPaths::offPath(), $this->createStub(FfprobeClient::class), new LanguageUtils(), new ResultHandler($this->createStub(LoggerInterface::class)), $this->sourceProbe('{"format":{"start_time":"0.000000"}}'), PageReadsFactory::none());
        $heard = [];

        $read = $reader->read('/videos/film.mkv', new SpeechAudioTrack(0, 'eac3', 6, '5.1(side)', 'EN', ''), static fn(): bool => false, static function (float $seconds) use (&$heard): void {
            $heard[] = $seconds;
        });

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([60.0, 60.0, 90.0], $heard);
    }

    /**
     * A recording whose clock starts at 40,001.4 seconds is read from that start, as the player
     * shows it, and a file whose clock starts a few frames from 0 on its own clock, as before.
     */
    public function testAFileWhoseClockStartsFarFrom0IsReadFromItsStart(): void
    {
        foreach (['40001.400000' => true, '-0.005000' => false] as $start => $shifted) {
            $argv = [];
            $runner = $this->createStub(CommandRunner::class);
            $runner->method('runWatched')->willReturnCallback(static function (CommandLine $command, $timeout, \Closure $onOutput) use (&$argv): Result {
                $argv = $command->argv();
                $onOutput(str_repeat("\x00", 4 * 100), '');

                return Result::success();
            });
            $reader = new SpeechProfileReader($runner, ToolPaths::offPath(), $this->createStub(FfprobeClient::class), new LanguageUtils(), new ResultHandler($this->createStub(LoggerInterface::class)), $this->sourceProbe('{"format":{"start_time":"' . $start . '"}}'), PageReadsFactory::none());

            self::assertTrue($reader->read('/videos/rec.ts', new SpeechAudioTrack(0, 'ac3', 2, 'stereo', 'EN', ''), static fn(): bool => false)->isSuccess());
            self::assertSame($shifted, in_array('-start_at_zero', $argv, true), (string) $start);
            self::assertLessThan(array_search('-i', $argv, true), (int) array_search('-copyts', $argv, true));
        }
    }

    private function sourceProbe(string $answer): SourceProbe
    {
        $runner = $this->createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::success());
        $runner->method('output')->willReturn($answer);

        return new SourceProbe($this->createStub(LoggerInterface::class), ToolPaths::offPath(), $runner);
    }
}

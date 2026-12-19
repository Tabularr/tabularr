<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileReader;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformReader;
use App\Streaming\SourceProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/WaveformReader.php
 *
 * The reader draws the track a player starts with, the one marked default or else the first,
 * turns what FFmpeg writes into one byte for each hundredth of a second however FFmpeg splits
 * it, and says so when a video has no sound to draw or FFmpeg wrote nothing.
 */
final class WaveformReaderTest extends TestCase
{
    public function testTheMainTrackIsTheDefaultOneOrElseTheFirst(): void
    {
        $first = new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'EN', '');
        $marked = new SpeechAudioTrack(1, 'eac3', 6, '5.1', 'FR', '', isDefault: true);

        self::assertSame($marked, WaveformReader::mainTrack([$first, $marked]));
        self::assertSame($first, WaveformReader::mainTrack([$first, new SpeechAudioTrack(1, 'ac3', 2, 'stereo', 'DE', '')]));
        self::assertNull(WaveformReader::mainTrack([]));
    }

    public function testWhatFfmpegWritesBecomesOneByteForEachHundredthOfASecond(): void
    {
        $argv = [];
        $runner = $this->createStub(CommandRunner::class);
        $runner->method('runWatched')->willReturnCallback(static function (CommandLine $command, $timeout, \Closure $onOutput) use (&$argv): Result {
            $argv = $command->argv();
            $floats = pack('g*', 1.0, 0.0, 0.1);
            $onOutput(substr($floats, 0, 5), '');
            $onOutput(substr($floats, 5), '');

            return Result::success();
        });

        $read = $this->reader($runner, [new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'EN', ''), new SpeechAudioTrack(1, 'ac3', 6, '5.1', 'EN', '', isDefault: true)])
            ->read('/videos/film.mkv', static fn(): bool => false);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(new Waveform("\xFF\x00\xAA", 1), $read->getValue());
        self::assertSame('0:a:1', $argv[array_search('-map', $argv, true) + 1]);
    }

    public function testAVideoWithNoAudioTrackHasNoWaveform(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::never())->method('runWatched');

        $read = $this->reader($runner, [])->read('/videos/silent.mkv', static fn(): bool => false);

        self::assertTrue($read->isFailure());
        self::assertSame('The video has no audio track to draw.', $read->getMessage());
    }

    public function testFfmpegThatWritesNothingIsAFailure(): void
    {
        $runner = $this->createStub(CommandRunner::class);
        $runner->method('runWatched')->willReturn(Result::success());

        $read = $this->reader($runner, [new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'EN', '')])->read('/videos/film.mkv', static fn(): bool => false);

        self::assertTrue($read->isFailure());
    }

    /** @param list<SpeechAudioTrack> $tracks */
    private function reader(CommandRunner $runner, array $tracks): WaveformReader
    {
        $speech = $this->createStub(SpeechProfileReader::class);
        $speech->method('tracks')->willReturn(Result::successWithArray($tracks));
        $probeRunner = $this->createStub(CommandRunner::class);
        $probeRunner->method('run')->willReturn(Result::success());
        $probeRunner->method('output')->willReturn('{"format":{"start_time":"0.000000"}}');
        $logger = $this->createStub(LoggerInterface::class);

        return new WaveformReader($runner, ToolPaths::offPath(), $speech, new SourceProbe($logger, ToolPaths::offPath(), $probeRunner), new ResultHandler($logger));
    }
}

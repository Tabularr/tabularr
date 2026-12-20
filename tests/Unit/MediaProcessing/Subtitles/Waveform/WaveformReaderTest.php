<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\Core\Files\PageReads;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileReader;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformReader;
use App\Streaming\SourceProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\PageReadsFactory;
use Tests\Support\ToolPaths;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/WaveformReader.php
 *
 * The reader draws the track in the subtitle's language where the video has one, else the one
 * marked default, else the first, turns what FFmpeg writes into one byte for each hundredth of a second however FFmpeg splits
 * it, and says so when a video has no sound to draw or FFmpeg wrote nothing.
 */
final class WaveformReaderTest extends TestCase
{
    public function testTheTrackInTheSubtitlesLanguageComesBeforeTheDefaultOne(): void
    {
        $japanese = new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'JA', '', isDefault: true);
        $english = new SpeechAudioTrack(1, 'eac3', 6, '5.1', 'EN', '');
        $commentary = new SpeechAudioTrack(2, 'aac', 2, 'stereo', 'EN', 'Commentary', isCommentary: true);

        self::assertSame($english, WaveformReader::trackFor([$japanese, $commentary, $english], 'EN'));
        self::assertSame($english, WaveformReader::trackFor([$japanese, $commentary, $english], 'en'));
        self::assertSame($japanese, WaveformReader::trackFor([$japanese, $english], 'FR'));
        self::assertSame($japanese, WaveformReader::trackFor([$japanese, $english], null));
    }

    public function testWithNoTrackInTheLanguageTheDefaultOneOrElseTheFirstIsDrawn(): void
    {
        $first = new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'EN', '');
        $marked = new SpeechAudioTrack(1, 'eac3', 6, '5.1', 'FR', '', isDefault: true);

        self::assertSame($marked, WaveformReader::trackFor([$first, $marked], 'DE'));
        self::assertSame($first, WaveformReader::trackFor([$first, new SpeechAudioTrack(1, 'ac3', 2, 'stereo', 'DE', '')], null));
        self::assertNull(WaveformReader::trackFor([], 'EN'));
    }

    public function testTheTrackOfALanguageIsTheOneTheVideosTracksAnswer(): void
    {
        $tracks = [new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'JA', '', isDefault: true), new SpeechAudioTrack(1, 'ac3', 6, '5.1', 'EN', '')];

        $chosen = $this->reader($this->createStub(CommandRunner::class), $tracks)->trackOf('/videos/film.mkv', 'EN');

        self::assertTrue($chosen->isSuccess(), $chosen->getMessage());
        self::assertSame($tracks[1], $chosen->getValue());
        $silent = $this->reader($this->createStub(CommandRunner::class), [])->trackOf('/videos/silent.mkv', 'EN');
        self::assertTrue($silent->isFailure());
        self::assertSame('The video has no audio track to draw.', $silent->getMessage());
        self::assertSame(SpeechProfileRefusal::NoAudio, $silent->getFailureReason());
    }

    public function testTheTrackAPageChoseIsFoundByItsPlaceAndAGoneOneIsAFailure(): void
    {
        $tracks = [new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'JA', '', isDefault: true), new SpeechAudioTrack(1, 'ac3', 6, '5.1', 'EN', '')];
        $reader = $this->reader($this->createStub(CommandRunner::class), $tracks);

        $found = $reader->trackAt('/videos/film.mkv', 1);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame($tracks[1], $found->getValue());
        self::assertTrue($reader->trackAt('/videos/film.mkv', 2)->isFailure());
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

        $read = $this->reader($runner, [])
            ->read('/videos/film.mkv', new SpeechAudioTrack(1, 'ac3', 6, '5.1', 'EN', '', isDefault: true), static fn(): bool => false);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(new Waveform("\xFF\x00\xAA", 1), $read->getValue());
        self::assertSame('0:a:1', $argv[array_search('-map', $argv, true) + 1]);
    }

    public function testFfmpegThatWritesNothingIsAFailure(): void
    {
        $runner = $this->createStub(CommandRunner::class);
        $runner->method('runWatched')->willReturn(Result::success());

        $read = $this->reader($runner, [])->read('/videos/film.mkv', new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'EN', ''), static fn(): bool => false);

        self::assertTrue($read->isFailure());
    }

    /** @param list<SpeechAudioTrack> $tracks */
    private function reader(CommandRunner $runner, array $tracks, ?PageReads $reads = null): WaveformReader
    {
        $speech = $this->createStub(SpeechProfileReader::class);
        $speech->method('tracks')->willReturn(Result::successWithArray($tracks));
        $probeRunner = $this->createStub(CommandRunner::class);
        $probeRunner->method('run')->willReturn(Result::success());
        $probeRunner->method('output')->willReturn('{"format":{"start_time":"0.000000"}}');
        $logger = $this->createStub(LoggerInterface::class);

        return new WaveformReader($runner, ToolPaths::offPath(), $speech, new SourceProbe($logger, ToolPaths::offPath(), $probeRunner), new ResultHandler($logger), $reads ?? PageReadsFactory::none());
    }
}

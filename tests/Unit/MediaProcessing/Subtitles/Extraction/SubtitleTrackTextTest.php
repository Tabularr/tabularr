<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\ReadsSubtitleTracks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Extraction/SubtitleTrackText.php
 *
 * A track of an MKV is read by the extractor the embedded text cache uses, with the times the file
 * holds, which mkvmerge writes back as they are, so an edit that changes no time moves no cue. A
 * track of an MP4 is read as ffmpeg writes it back. A track of an MKV whose clock starts far from 0
 * is read on the clock the player shows it on, as every other reader of its subtitles, its speech
 * profile, and its waveform reads it, and on the file's own clock when an edit is written back.
 */
final class SubtitleTrackTextTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReadsSubtitleTracks;

    private const string SRT = "1\n00:10:01,000 --> 00:10:02,000\nHello\n";

    private const string VTT = "WEBVTT\n\nNOTE kept\n\n00:10:01.000 --> 00:10:02.000 line:85%\nHello\n";

    private const string FAR = '599.979000';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('track-text');
    }

    public function testAnMkvTrackIsReadWithMkvextractWithTheTimesTheFileHolds(): void
    {
        self::assertSame(self::SRT, $this->read('/tv/.tmp/copy.mkv', 2));
        self::assertSame(['mkvextract', 'tracks', '/tv/.tmp/copy.mkv'], array_slice($this->trackCommands[0], 0, 3));
        self::assertStringStartsWith('3:', $this->trackCommands[0][3], 'The third subtitle track is track 3 of the file, after its video.');
    }

    public function testAWebVttTrackOfAnMkvKeepsItsNotesAndItsSettings(): void
    {
        self::assertSame(self::VTT, $this->read('/tv/.tmp/copy.mkv', 1, 'vtt'));
    }

    /** mkvextract refuses the WebVTT codec ffmpeg writes, so ffmpeg reads it, on the file's own times. */
    public function testAWebVttTrackFfmpegWroteIsReadWithFfmpeg(): void
    {
        self::assertSame(self::VTT, $this->read('/tv/.tmp/copy.mkv', 0, 'vtt'));
        self::assertSame(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-copyts', '-i', '/tv/.tmp/copy.mkv', '-map', '0:1', '-c:s', 'copy'], array_slice($this->trackCommands[0], 0, 12));
    }

    public function testNoFileIsLeftOfAReadTrack(): void
    {
        $this->read('/tv/.tmp/copy.mkv', 2);

        $left = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS));
        self::assertSame([], array_values(array_filter(iterator_to_array($left, false), static fn(mixed $file): bool => $file instanceof \SplFileInfo && $file->isFile())));
    }

    /**
     * The web server answers several requests in one process, so two reads at once share its temp
     * folder. The same track number of two videos is one file name, so each read needs a folder of
     * its own, or one read deletes the other's file or gives its text.
     */
    public function testTwoReadsAtOnceNeverWriteToOneFile(): void
    {
        $reader = $this->reader();
        self::assertTrue($reader->read('/tv/.tmp/copy.mkv', 2, 'srt')->isSuccess());
        self::assertTrue($reader->read('/tv/.tmp/other.mkv', 2, 'srt')->isSuccess());

        $outputs = array_map(static fn(array $argv): string => explode(':', $argv[3], 2)[1], $this->trackCommands);
        self::assertCount(2, $outputs);
        self::assertSame(basename($outputs[0]), basename($outputs[1]));
        self::assertNotSame(dirname($outputs[0]), dirname($outputs[1]));
        foreach ($outputs as $output) {
            self::assertDirectoryDoesNotExist(dirname($output), 'A read takes its folder away.');
        }
    }

    public function testAnMp4TrackIsReadAsFfmpegWritesItBack(): void
    {
        self::assertSame(self::SRT, $this->read('/tv/.tmp/copy.mp4', 2));
        self::assertSame(
            ['ffmpeg', '-nostdin', '-loglevel', 'error', '-i', '/tv/.tmp/copy.mp4', '-map', '0:s:2', '-f', 'srt', 'pipe:1'],
            $this->trackCommands[0],
        );
    }

    /**
     * An MKV cut out of a longer recording starts 599.979 seconds from 0, and the player, the
     * preview of the library's file, the speech profile, and the waveform count its times from
     * that start, so a track of its copy in Staged Files is read on that clock too.
     */
    public function testAnMkvWhoseClockStartsFarFromZeroIsReadOnTheClockThePlayerShows(): void
    {
        self::assertSame("1\n00:00:01,021 --> 00:00:02,021\nHello\n", $this->read('/tv/.tmp/copy.mkv', 2, start: self::FAR));
        self::assertSame(599_979, $this->reader(self::FAR)->shiftMs('/tv/.tmp/copy.mkv'));
        self::assertSame(0, $this->reader()->shiftMs('/tv/.tmp/copy.mkv'), 'A clock that starts near 0 is the player\'s own.');
        self::assertSame(0, $this->reader(self::FAR)->shiftMs('/tv/.tmp/copy.mp4'), 'An MP4 is read as ffmpeg writes it back.');
    }

    /** An edit is written back on the file's own clock, so the track is read on it too. */
    public function testATrackIsReadOnTheFilesOwnClockForAnEditWrittenBack(): void
    {
        self::assertSame(self::SRT, $this->read('/tv/.tmp/copy.mkv', 2, start: self::FAR, onFileClock: true));
    }

    /** It holds no runner and no tool of its own, so every read of a track goes through the reader. */
    public function testEveryReadGoesThroughTheReader(): void
    {
        $types = array_map(
            static fn(\ReflectionParameter $parameter): string => (string) $parameter->getType(),
            (new \ReflectionMethod(\App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText::class, '__construct'))->getParameters(),
        );

        self::assertContains(\App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader::class, $types);
        self::assertNotContains(\App\Core\Process\CommandRunner::class, $types);
        self::assertNotContains(\App\Core\Process\ToolPathResolver::class, $types);
    }

    public function testATrackTheVideoDoesNotHoldIsAFailure(): void
    {
        self::assertTrue($this->reader()->read('/tv/.tmp/copy.mkv', 7, 'srt')->isFailure());
    }

    private function read(string $path, int $ordinal, string $format = 'srt', string $start = '0.000000', bool $onFileClock = false): string
    {
        $read = $this->reader($start)->read($path, $ordinal, $format, $onFileClock);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    private function reader(string $start = '0.000000'): SubtitleTrackText
    {
        return $this->trackText([['D_WEBVTT/SUBTITLES', self::VTT], ['S_TEXT/WEBVTT', self::VTT], ['S_TEXT/UTF8', self::SRT]], $this->folder, $start);
    }
}

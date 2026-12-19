<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\AnswersSourceProbes;
use Tests\Support\ToolPaths;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Extraction/SubtitleTrackText.php
 *
 * A track of an MKV is read with the times the file holds, which mkvmerge writes back as they are,
 * so an edit that changes no time moves no cue. ffmpeg would take the file's first time off them,
 * which is not 0 when an audio track starts before the video, as an AAC track does. A track of an
 * MP4 is read as ffmpeg writes it back. A track of an MKV whose clock starts far from 0 is read on
 * the clock the player shows it on, as every other reader of its subtitles, its speech profile, and
 * its waveform reads it, and on the file's own clock when an edit is written back.
 */
final class SubtitleTrackTextTest extends TestCase
{
    use AnswersSourceProbes;

    private const string FAR = '{"format":{"start_time":"599.979000"},"streams":[{"codec_type":"video","codec_name":"h264"}]}';

    public function testAnMkvTrackIsReadWithTheTimesTheFileHolds(): void
    {
        self::assertSame(
            ['ffmpeg', '-nostdin', '-loglevel', 'error', '-copyts', '-i', '/tv/.tmp/copy.mkv', '-map', '0:s:2', '-f', 'srt', 'pipe:1'],
            $this->argv('/tv/.tmp/copy.mkv'),
        );
    }

    public function testAnMp4TrackIsReadAsFfmpegWritesItBack(): void
    {
        self::assertSame(
            ['ffmpeg', '-nostdin', '-loglevel', 'error', '-i', '/tv/.tmp/copy.mp4', '-map', '0:s:2', '-f', 'srt', 'pipe:1'],
            $this->argv('/tv/.tmp/copy.mp4'),
        );
    }

    /**
     * An MKV cut out of a longer recording starts 599.979 seconds from 0, and the player, the
     * preview of the library's file, the speech profile, and the waveform count its times from
     * that start, so a track of its copy in Staged Files is read on that clock too.
     */
    public function testAnMkvWhoseClockStartsFarFromZeroIsReadOnTheClockThePlayerShows(): void
    {
        self::assertSame(
            ['ffmpeg', '-nostdin', '-loglevel', 'error', '-copyts', '-start_at_zero', '-i', '/tv/.tmp/copy.mkv', '-map', '0:s:2', '-f', 'srt', 'pipe:1'],
            $this->argv('/tv/.tmp/copy.mkv', self::FAR),
        );
        self::assertSame(599_979, $this->reader(self::FAR)->shiftMs('/tv/.tmp/copy.mkv'));
        self::assertSame(0, $this->reader()->shiftMs('/tv/.tmp/copy.mkv'), 'A clock that starts near 0 is the player\'s own.');
        self::assertSame(0, $this->reader(self::FAR)->shiftMs('/tv/.tmp/copy.mp4'), 'An MP4 is read as ffmpeg writes it back.');
    }

    /** An edit is written back on the file's own clock, so the track is read on it too. */
    public function testATrackIsReadOnTheFilesOwnClockForAnEditWrittenBack(): void
    {
        self::assertSame(
            ['ffmpeg', '-nostdin', '-loglevel', 'error', '-copyts', '-i', '/tv/.tmp/copy.mkv', '-map', '0:s:2', '-f', 'srt', 'pipe:1'],
            $this->argv('/tv/.tmp/copy.mkv', self::FAR, onFileClock: true),
        );
    }

    /** @return list<string> */
    private function argv(string $path, ?string $probe = null, bool $onFileClock = false): array
    {
        $argv = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$argv): Result {
            $argv = $command->argv();

            return Result::success();
        });
        $runner->method('stdout')->willReturn("1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        $read = $this->reader($probe, $runner)->read($path, 2, 'srt', $onFileClock);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $argv;
    }

    private function reader(?string $probe = null, ?CommandRunner $runner = null): SubtitleTrackText
    {
        return new SubtitleTrackText(
            $runner ?? self::createStub(CommandRunner::class),
            ToolPaths::offPath(),
            self::createStub(ResultHandler::class),
            $probe === null ? self::sourceProbe() : self::sourceProbe($probe),
        );
    }
}

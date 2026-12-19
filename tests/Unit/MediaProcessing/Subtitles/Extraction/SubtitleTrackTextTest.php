<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Extraction/SubtitleTrackText.php
 *
 * A track of an MKV is read with the times the file holds, which mkvmerge writes back as they are,
 * so an edit that changes no time moves no cue. ffmpeg would take the file's first time off them,
 * which is not 0 when an audio track starts before the video, as an AAC track does. A track of an
 * MP4 is read as ffmpeg writes it back.
 */
final class SubtitleTrackTextTest extends TestCase
{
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

    /** @return list<string> */
    private function argv(string $path): array
    {
        $argv = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$argv): Result {
            $argv = $command->argv();

            return Result::success();
        });
        $runner->method('stdout')->willReturn("1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        $read = (new SubtitleTrackText($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class)))->read($path, 2, 'srt');
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $argv;
    }
}

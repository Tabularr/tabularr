<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Waveform\WaveformCommand;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/WaveformCommand.php
 *
 * The FFmpeg command a waveform read runs: one decode of the chosen track down to one channel,
 * the loudness of each hundredth of a second as floats on standard output, and the container's
 * own timeline from time 0, so a cue's time and the waveform's line up. No test runs FFmpeg; the
 * lab guest ran these commands.
 */
final class WaveformCommandTest extends TestCase
{
    public function testATrackIsReadAsOneChannelAtAHundredValuesASecond(): void
    {
        $command = WaveformCommand::build(self::ffmpeg(), '/media/Show/S01E01.mkv', self::track(1, 'eac3'));

        self::assertSame([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-copyts',
            '-i', '/media/Show/S01E01.mkv',
            '-map', '0:a:1',
            '-af', 'aresample=8000:async=1:first_pts=0,aformat=channel_layouts=mono,aeval=abs(val(0)),aresample=100,aformat=sample_fmts=flt',
            '-f', 'f32le', 'pipe:1',
        ], $command->argv());
        self::assertSame(ExternalTool::Ffmpeg, $command->tool());
    }

    public function testAVideoWhoseTimelineStartsLaterIsReadFromZero(): void
    {
        $command = WaveformCommand::build(self::ffmpeg(), '/media/Film.ts', self::track(0, 'ac3'), 1.4);

        self::assertContains('-start_at_zero', $command->argv());
    }

    public function testADtsTrackDecodesOnlyItsCore(): void
    {
        $argv = WaveformCommand::build(self::ffmpeg(), '/media/Film.mkv', self::track(0, 'dts'))->argv();

        self::assertSame('1', $argv[array_search('-core_only', $argv, true) + 1]);
        self::assertLessThan(array_search('-i', $argv, true), array_search('-core_only', $argv, true), 'A decoder option goes before the input it is for.');
        self::assertNotContains('-core_only', WaveformCommand::build(self::ffmpeg(), '/media/Film.mkv', self::track(0, 'truehd'))->argv());
    }

    private static function ffmpeg(): CommandLine
    {
        return CommandLine::forTool(ExternalTool::Ffmpeg, 'ffmpeg');
    }

    private static function track(int $index, string $codec): SpeechAudioTrack
    {
        return new SpeechAudioTrack($index, $codec, 6, '5.1', 'EN', '');
    }
}

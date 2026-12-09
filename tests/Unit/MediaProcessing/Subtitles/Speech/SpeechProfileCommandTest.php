<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileCommand;
use PHPUnit\Framework\TestCase;

/**
 * The FFmpeg command a speech profile read runs: one decode of the chosen track, the center
 * channel where the layout has one and the downmix where it has none, the design's band filters,
 * 100 values a second as floats on standard output, one decoding thread, and the container's own
 * timeline padded from time 0. No test runs FFmpeg; the lab guest ran these commands.
 */
final class SpeechProfileCommandTest extends TestCase
{
    private const string BAND = 'highpass=f=300,highpass=f=300,lowpass=f=3400,lowpass=f=3400,'
        . 'aeval=val(0)*val(0),lowpass=f=30,lowpass=f=30,aresample=100:filter_size=64,aformat=sample_fmts=flt';

    public function testASurroundTrackIsReadFromItsCenterChannel(): void
    {
        $command = SpeechProfileCommand::build(self::ffmpeg(), '/media/Film (2024)/Film.mkv', self::track(2, 6, '5.1(side)'));

        self::assertSame([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
            '-threads', '1', '-copyts', '-i', '/media/Film (2024)/Film.mkv',
            '-map', '0:a:2',
            '-af', 'pan=mono|c0=FC,aresample=16000:async=1:first_pts=0,' . self::BAND,
            '-f', 'f32le', 'pipe:1',
        ], $command->argv());
        self::assertSame(ExternalTool::Ffmpeg, $command->tool());
    }

    public function testAStereoTrackIsReadFromTheDownmix(): void
    {
        $command = SpeechProfileCommand::build(self::ffmpeg(), '/media/Show/S01E01.mkv', self::track(0, 2, 'stereo'));

        self::assertSame('0:a:0', $command->argv()[array_search('-map', $command->argv(), true) + 1]);
        self::assertSame(
            'aresample=16000:async=1:first_pts=0,aformat=channel_layouts=mono,' . self::BAND,
            $command->argv()[array_search('-af', $command->argv(), true) + 1],
        );
    }

    /**
     * @return iterable<string, array{int, string, SpeechChannel}>
     */
    public static function layouts(): iterable
    {
        yield 'mono reads its one channel through the downmix' => [1, 'mono', SpeechChannel::Downmix];
        yield 'stereo' => [2, 'stereo', SpeechChannel::Downmix];
        yield '2.1 has no center' => [3, '2.1', SpeechChannel::Downmix];
        yield 'quad has no center' => [4, 'quad', SpeechChannel::Downmix];
        yield '3.0' => [3, '3.0', SpeechChannel::Center];
        yield '5.1' => [6, '5.1', SpeechChannel::Center];
        yield '5.1(side)' => [6, '5.1(side)', SpeechChannel::Center];
        yield '7.1' => [8, '7.1', SpeechChannel::Center];
        yield 'an Atmos bed of 7.1.4' => [12, '7.1.4', SpeechChannel::Center];
        yield 'six channels with no named layout' => [6, '', SpeechChannel::Downmix];
        yield 'a custom layout that names the center' => [3, 'fl+fr+fc', SpeechChannel::Center];
        yield 'a custom layout without one' => [3, 'fl+fr+lfe', SpeechChannel::Downmix];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('layouts')]
    public function testTheChannelFollowsTheLayout(int $channels, string $layout, SpeechChannel $channel): void
    {
        self::assertSame($channel, self::track(0, $channels, $layout)->channel());
    }

    private static function ffmpeg(): CommandLine
    {
        return CommandLine::forTool(ExternalTool::Ffmpeg, 'ffmpeg');
    }

    private static function track(int $index, int $channels, string $layout): SpeechAudioTrack
    {
        return new SpeechAudioTrack($index, 'eac3', $channels, $layout, 'EN', '');
    }
}

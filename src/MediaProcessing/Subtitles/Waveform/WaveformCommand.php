<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\Core\Process\CommandLine;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;

/**
 * The FFmpeg command that reads the waveform of one audio track: one decode of that track, mixed
 * to one channel at 8 kHz, whose absolute value a last resample averages to 100 values a second,
 * written to standard output as little-endian 32-bit floats.
 *
 * The waveform keeps the timeline the player shows, as a speech profile does: `-copyts` keeps the
 * times the file holds, the first resample pads the track with silence from time 0, and
 * `-start_at_zero` takes off the start of a file whose clock starts far from 0. A DTS track is
 * decoded from its core alone, which is the same sound for a waveform and, measured on a three-hour
 * DTS-HD Master Audio film, took 54 seconds where the whole track took 66 to 73.
 */
final class WaveformCommand
{
    /** How many values FFmpeg writes for each second of the track, which the last resample sets. */
    public const int VALUES_PER_SECOND = 100;

    /** How many bytes each value FFmpeg writes takes, a little-endian 32-bit float. */
    public const int BYTES_PER_VALUE = 4;

    /** The filters from the decoded track to the mean level of each hundredth of a second. */
    public const string FILTERS = 'aresample=8000:async=1:first_pts=0,aformat=channel_layouts=mono,aeval=abs(val(0)),'
        . 'aresample=' . self::VALUES_PER_SECOND . ',aformat=sample_fmts=flt';

    /**
     * The command that reads this track of this file, from FFmpeg's command line with nothing
     * after its program. $shift is {@see \App\Streaming\SourceFacts::shift()} of the file.
     */
    public static function build(CommandLine $ffmpeg, string $path, SpeechAudioTrack $track, float $shift = 0.0): CommandLine
    {
        return $ffmpeg
            ->with('-nostdin', '-hide_banner', '-loglevel', 'error')
            ->with('-copyts')
            ->withWhen($shift !== 0.0, '-start_at_zero')
            ->withWhen($track->codec === 'dts', '-core_only', '1')
            ->with('-i', $path)
            ->with('-map', '0:a:' . $track->index)
            ->with('-af', self::FILTERS)
            ->with('-f', 'f32le', 'pipe:1');
    }
}

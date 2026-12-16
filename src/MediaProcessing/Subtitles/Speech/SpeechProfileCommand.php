<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Process\CommandLine;

/**
 * The FFmpeg command that reads the speech profile of one audio track: one decode of that track,
 * through a chain of filters, to the power of the speech band a hundred times a second, written
 * to standard output as little-endian 32-bit floats.
 *
 * The chain takes the center channel where the layout has one and FFmpeg's downmix to one
 * channel where it has none, at 16 kHz. Two passes each of a 300 Hz high-pass and a 3,400 Hz
 * low-pass keep the band of speech, with edges steep enough that a score under 300 Hz and hiss
 * over 3,400 Hz stay out. The square of each sample is its power, two passes of a 30 Hz
 * low-pass smooth it, and the last resample takes it to 100 values a second.
 *
 * The profile keeps the container's timeline: `-copyts` keeps the times the file holds, and the
 * first resample pads the track with silence from time 0 and fills any gap in it, so value n is
 * hundredth n of the subtitle's own clock however late the track starts. A file whose own clock
 * starts far from 0, as a recording of a broadcast's does, is played from 0, so its profile counts
 * from that start too, which `-start_at_zero` takes off every time as the player does. FFmpeg decodes on one
 * thread, which is how the read was measured, at about two and a half cores for the filters.
 */
final class SpeechProfileCommand
{
    /** How many values FFmpeg writes for each second of the track, which the last resample sets. */
    public const int VALUES_PER_SECOND = 100;

    /** How many bytes each value takes, a little-endian 32-bit float. */
    public const int BYTES_PER_VALUE = 4;

    /** The filters after the channel is taken, from the band of speech to 100 values a second. */
    private const string SPEECH_BAND_POWER = 'highpass=f=300,highpass=f=300,lowpass=f=3400,lowpass=f=3400,'
        . 'aeval=val(0)*val(0),lowpass=f=30,lowpass=f=30,aresample=' . self::VALUES_PER_SECOND . ':filter_size=64,aformat=sample_fmts=flt';

    /** The resample to 16 kHz that also pads the track with silence from time 0. */
    private const string FROM_TIME_ZERO = 'aresample=16000:async=1:first_pts=0';

    /**
     * The command that reads this track of this file, from FFmpeg's command line with nothing
     * after its program. $shift is {@see \App\Streaming\SourceFacts::shift()} of the file.
     */
    public static function build(CommandLine $ffmpeg, string $path, SpeechAudioTrack $track, float $shift = 0.0): CommandLine
    {
        return $ffmpeg
            ->with('-nostdin', '-hide_banner', '-loglevel', 'error')
            ->with('-threads', '1', '-copyts')
            ->withWhen($shift !== 0.0, '-start_at_zero')
            ->with('-i', $path)
            ->with('-map', '0:a:' . $track->index)
            ->with('-af', self::filterChain($track->channel()))
            ->with('-f', 'f32le', 'pipe:1');
    }

    /** The filters that read the speech band of this channel. */
    public static function filterChain(SpeechChannel $channel): string
    {
        return match ($channel) {
            SpeechChannel::Center  => 'pan=mono|c0=FC,' . self::FROM_TIME_ZERO . ',' . self::SPEECH_BAND_POWER,
            SpeechChannel::Downmix => self::FROM_TIME_ZERO . ',aformat=channel_layouts=mono,' . self::SPEECH_BAND_POWER,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

/**
 * The waveform of one audio track of a video: one byte for each hundredth of a second from time 0
 * of the clock the player shows, as {@see WaveformEncoder} writes it, and the track it was read from,
 * counted among the video's audio tracks as FFmpeg counts them.
 */
final readonly class Waveform
{
    public function __construct(
        public string $levels,
        public int $audioStream,
    ) {}
}

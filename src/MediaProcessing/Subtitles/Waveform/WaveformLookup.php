<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;

/**
 * What a look for a video's waveform found: the audio track the subtitle's language chooses, the
 * size and modified time the file has now, and the waveform kept for both, or null when the track
 * has to be read.
 */
final readonly class WaveformLookup
{
    public function __construct(
        public SpeechAudioTrack $track,
        public int $fileSize,
        public int $fileMtime,
        public ?Waveform $kept,
    ) {}
}

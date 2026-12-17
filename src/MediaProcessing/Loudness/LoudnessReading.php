<?php

declare(strict_types=1);

namespace App\MediaProcessing\Loudness;

/**
 * What one music file measured: the loudness of each of its 400-millisecond blocks, which ITU-R
 * BS.1770 gates into the file's loudness and an album pools with its other files, its sample peak
 * as a fraction of full scale, and how many errors FFmpeg reported while it decoded the file.
 *
 * The peak of a file decoded to floating point, such as an MP3, AAC, Vorbis, or Opus file, can pass
 * 1.0, and is kept as measured.
 */
final readonly class LoudnessReading
{
    /**
     * @param list<float> $blocks Each block's loudness in LUFS, in order.
     */
    public function __construct(
        public array $blocks,
        public float $peak,
        public int $decodeErrors = 0,
    ) {}

    /** The file's loudness in LUFS, gated as BS.1770 says, or null for a file too short or silent. */
    public function loudness(): ?float
    {
        return ReplayGain::gatedLoudness($this->blocks);
    }
}

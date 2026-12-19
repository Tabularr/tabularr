<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

/**
 * How a request that asked for a waveform not kept yet ended: it read the waveform, it joined a
 * read another request runs, or it stopped the read because no page waited for it any longer.
 */
final readonly class WaveformReadOutcome
{
    private function __construct(
        public ?Waveform $waveform,
        public bool $joined,
    ) {}

    public static function read(Waveform $waveform): self
    {
        return new self($waveform, false);
    }

    public static function joined(): self
    {
        return new self(null, true);
    }

    public static function stopped(): self
    {
        return new self(null, false);
    }
}

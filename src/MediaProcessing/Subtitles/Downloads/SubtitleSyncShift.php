<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * What a subtitle manager's own sync did to a subtitle's timing, as its history records it: how
 * far it moved every line, and by what factor it stretched the times before that.
 *
 * Bazarr runs ffsubsync, which lines a subtitle up with the video's sound, after a download when
 * that is on and when a person asks for it, and its history row of the sync names the offset in
 * seconds and the frame rate factor. A positive offset moved the lines later. A factor of 1, or
 * of 0, which Bazarr writes when ffsubsync found none, left the speed as it was.
 */
final readonly class SubtitleSyncShift
{
    /** An offset this small moves no line a viewer could tell from where it was. */
    public const int UNNOTICED_MS = 50;

    /** A factor this close to 1 changes no line's time by more than a frame over a film. */
    public const float UNNOTICED_SCALE = 0.0005;

    public function __construct(
        public int $offsetMs,
        public float $scale,
    ) {}

    /** Whether the sync moved the lines by anything a viewer could notice. */
    public function moved(): bool
    {
        return abs($this->offsetMs) >= self::UNNOTICED_MS || $this->stretched();
    }

    /** Whether the sync changed the speed of the lines, which a factor of 0 never does. */
    public function stretched(): bool
    {
        return $this->scale > 0.0 && abs($this->scale - 1.0) >= self::UNNOTICED_SCALE;
    }
}

<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\Core\ScriptTaskApi;

/**
 * A video track's bitrate as {@see VideoBitrate} works it out: the figure in bits a second, or null
 * when nothing gives one, where it comes from, null for MediaInfo's own figure, and the track's own
 * figure when the file's took its place.
 */
#[ScriptTaskApi('What VideoBitrate answers.')]
final readonly class VideoBitrateFigure
{
    public function __construct(
        public ?float              $bitsPerSecond,
        public ?VideoBitrateSource $source = null,
        public ?int                $trackFigure = null,
    ) {}

    /** The figure rounded to whole bits a second, as the track's row stores it. */
    public function stored(): ?int
    {
        return $this->bitsPerSecond === null ? null : (int) round($this->bitsPerSecond);
    }
}

<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\SubtitleTrack;

/**
 * One subtitle track as it stood before a workflow changed it.
 *
 * A `SubtitleTrack` is rewritten in place as its file is converted, so this copy is what
 * still knows the format the track had. The track number is its stream order when known,
 * because an MP4 track's id counts only the subtitle tracks.
 */
final readonly class SubtitleTrackSummary
{
    public function __construct(
        public int    $trackId,
        public string $language,
        public string $format,
        public string $title = '',
    ) {}

    public static function of(SubtitleTrack $track): self
    {
        return new self($track->getStreamOrder() ?? $track->getId(), $track->getLanguage(), $track->getExtension(), $track->getTitle());
    }
}
